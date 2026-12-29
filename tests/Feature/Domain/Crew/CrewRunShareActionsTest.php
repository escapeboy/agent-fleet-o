<?php

declare(strict_types=1);

namespace Tests\Feature\Domain\Crew;

use App\Domain\Agent\Models\Agent;
use App\Domain\Audit\Models\AuditEntry;
use App\Domain\Crew\Actions\EnableCrewRunShareAction;
use App\Domain\Crew\Actions\RevokeCrewRunShareAction;
use App\Domain\Crew\Enums\CrewExecutionStatus;
use App\Domain\Crew\Exceptions\InvalidCrewExecutionStateException;
use App\Domain\Crew\Models\Crew;
use App\Domain\Crew\Models\CrewExecution;
use App\Domain\Shared\Models\Team;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use InvalidArgumentException;
use Tests\TestCase;

class CrewRunShareActionsTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private Team $team;

    private Crew $crew;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
        $this->user = User::factory()->create();
        $this->team = Team::factory()->create(['owner_id' => $this->user->id]);
        $this->user->update(['current_team_id' => $this->team->id]);
        $this->team->users()->attach($this->user, ['role' => 'owner']);

        $agent = Agent::factory()->for($this->team)->create();
        $this->crew = Crew::factory()->for($this->team)->create([
            'coordinator_agent_id' => $agent->id,
            'qa_agent_id' => $agent->id,
        ]);
    }

    public function test_enable_stores_a_token_and_expiry_and_replaces_them(): void
    {
        $this->freezeSecond();
        $run = $this->makeRun();
        $enable = app(EnableCrewRunShareAction::class);

        $first = $enable->execute($run, $this->user);
        $token = (string) $first->getAttribute('share_token');

        $this->assertMatchesRegularExpression('/^[a-f0-9]{64}$/', $token);
        $this->assertTrue($first->isShared());
        $stored = CrewExecution::withoutGlobalScopes()->findOrFail($run->id);
        $this->assertEquals(now()->addDays(30), $stored->getAttribute('share_expires_at'));
        $this->assertSame(['show_costs' => false], $stored->getAttribute('share_config'));
        $this->get('/share/crew-run/'.$token)->assertOk();

        $second = $enable->execute($run, $this->user, 7, true);

        $this->assertNotSame($token, $second->getAttribute('share_token'));
        $this->assertSame(
            ['show_costs' => true],
            CrewExecution::withoutGlobalScopes()->findOrFail($run->id)->getAttribute('share_config'),
        );
        $this->get('/share/crew-run/'.$token)->assertNotFound();
        $this->get('/share/crew-run/'.$second->getAttribute('share_token'))->assertOk();
    }

    public function test_revoke_clears_the_columns_and_can_be_repeated(): void
    {
        $run = $this->makeRun();
        $token = app(EnableCrewRunShareAction::class)->execute($run, $this->user)->getAttribute('share_token');
        $run->forceFill(['status' => CrewExecutionStatus::Executing])->save();

        app(RevokeCrewRunShareAction::class)->execute($run, $this->user);
        app(RevokeCrewRunShareAction::class)->execute($run, $this->user);

        $fresh = $run->fresh();
        $this->assertNull($fresh?->getAttribute('share_token'));
        $this->assertNull($fresh?->getAttribute('share_expires_at'));
        $this->assertNull($fresh?->getAttribute('share_config'));
        $this->assertFalse($fresh?->isShared());
        $this->get('/share/crew-run/'.$token)->assertNotFound();
        $this->assertSame(1, $this->audit('crew.execution_share_revoked')->count());
    }

    public function test_unfinished_runs_and_bad_expiry_are_refused(): void
    {
        $enable = app(EnableCrewRunShareAction::class);

        foreach ([0, 91, -1] as $days) {
            try {
                $enable->execute($this->makeRun(), $this->user, $days);
                $this->fail("Expiry of {$days} days was accepted.");
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }

        $run = $this->makeRun(CrewExecutionStatus::Executing);
        try {
            $enable->execute($run, $this->user);
            $this->fail('An unfinished run was shared.');
        } catch (InvalidCrewExecutionStateException) {
            $this->assertNull($run->fresh()?->getAttribute('share_token'));
        }
    }

    public function test_viewers_and_outsiders_are_refused(): void
    {
        $run = $this->makeRun();
        $viewer = User::factory()->create(['current_team_id' => $this->team->id]);
        $this->team->users()->attach($viewer, ['role' => 'viewer']);
        $outsider = User::factory()->create();

        foreach ([$viewer, $outsider] as $actor) {
            foreach ([EnableCrewRunShareAction::class, RevokeCrewRunShareAction::class] as $action) {
                try {
                    app($action)->execute($run, $actor);
                    $this->fail("{$action} was allowed.");
                } catch (AuthorizationException) {
                    $this->addToAssertionCount(1);
                }
            }
        }

        $this->assertNull($run->fresh()?->getAttribute('share_token'));
    }

    public function test_changes_are_audited_without_the_token_and_the_token_is_hidden(): void
    {
        $run = $this->makeRun();
        $shared = app(EnableCrewRunShareAction::class)->execute($run, $this->user);
        $token = (string) $shared->getAttribute('share_token');
        $this->assertArrayNotHasKey('share_token', $shared->toArray());
        app(RevokeCrewRunShareAction::class)->execute($run, $this->user);

        foreach (['crew.execution_share_enabled', 'crew.execution_share_revoked'] as $event) {
            $entry = $this->audit($event)->sole();
            $this->assertSame($this->user->id, $entry->user_id);
            $this->assertSame($run->id, $entry->subject_id);
            $this->assertStringNotContainsString($token, (string) json_encode($entry->toArray()));
        }

        $properties = $this->audit('crew.execution_share_enabled')->sole()->properties;
        $this->assertArrayHasKey('expires_at', $properties);
        $this->assertFalse($properties['show_costs']);
    }

    private function audit(string $event)
    {
        return AuditEntry::withoutGlobalScopes()->where('event', $event)->get();
    }

    private function makeRun(CrewExecutionStatus $status = CrewExecutionStatus::Completed): CrewExecution
    {
        return CrewExecution::create([
            'team_id' => $this->team->id,
            'crew_id' => $this->crew->id,
            'goal' => 'Share me',
            'status' => $status,
            'config_snapshot' => [],
            'total_cost_credits' => 0,
            'coordinator_iterations' => 0,
            'delegation_depth' => 0,
        ]);
    }
}

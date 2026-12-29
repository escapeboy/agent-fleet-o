<?php

declare(strict_types=1);

namespace Tests\Feature\Livewire\Crews;

use App\Domain\Agent\Models\Agent;
use App\Domain\Crew\Enums\CrewExecutionStatus;
use App\Domain\Crew\Models\Crew;
use App\Domain\Crew\Models\CrewExecution;
use App\Domain\Shared\Models\Team;
use App\Livewire\Crews\CrewDetailPage;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Livewire\Livewire;
use Tests\TestCase;

class CrewDetailShareRunTest extends TestCase
{
    use RefreshDatabase;

    private Team $team;

    private Crew $crew;

    private CrewExecution $execution;

    protected function setUp(): void
    {
        parent::setUp();

        $user = User::factory()->create();
        $this->team = Team::factory()->create(['owner_id' => $user->id]);
        $user->update(['current_team_id' => $this->team->id]);
        $this->team->users()->attach($user, ['role' => 'owner']);
        $this->actingAs($user);

        [$this->crew, $this->execution] = $this->makeRun();
    }

    public function test_owner_creates_and_revokes_a_link(): void
    {
        $page = Livewire::test(CrewDetailPage::class, ['crew' => $this->crew])
            ->set('activeTab', 'executions')
            ->assertSeeHtml("openShare('{$this->execution->id}')")
            ->assertSet('shareExpiresInDays', 30)
            ->assertSet('shareShowCosts', false)
            ->call('openShare', $this->execution->id)
            ->assertSee('Anyone with the link')
            ->call('createShareLink')
            ->assertHasNoErrors();

        $run = CrewExecution::withoutGlobalScopes()->findOrFail($this->execution->id);
        $token = (string) $run->getAttribute('share_token');
        $this->assertNotSame('', $token);

        $page->assertSee(route('crews.share', $token))
            ->assertSee(Carbon::parse($run->getAttribute('share_expires_at'))->toFormattedDateString())
            ->assertSee('the old link stops working')
            ->call('revokeShareLink')
            ->assertDontSee($token);

        $this->assertNull($this->execution->fresh()?->getAttribute('share_token'));

        $page->call('closeShare')->assertSet('shareRunId', null);
    }

    public function test_viewer_sees_no_button_or_url_and_is_forbidden(): void
    {
        $token = bin2hex(random_bytes(32));
        $this->execution->forceFill(['share_token' => $token, 'share_expires_at' => now()->addDay()])->save();

        $viewer = User::factory()->create(['current_team_id' => $this->team->id]);
        $this->team->users()->attach($viewer, ['role' => 'viewer']);
        $this->actingAs($viewer);

        foreach (['openShare', 'createShareLink', 'revokeShareLink', 'closeShare'] as $method) {
            Livewire::test(CrewDetailPage::class, ['crew' => $this->crew])
                ->set('activeTab', 'executions')
                ->assertDontSeeHtml('openShare(')
                ->assertDontSee($token)
                ->call($method, ...($method === 'openShare' ? [$this->execution->id] : []))
                ->assertForbidden();
        }

        $this->assertSame($token, $this->execution->fresh()?->getAttribute('share_token'));
    }

    public function test_a_run_of_another_crew_or_team_is_not_found(): void
    {
        [, $otherExecution] = $this->makeRun();
        $otherTeam = Team::factory()->create(['owner_id' => User::factory()->create()->id]);
        [, $foreign] = $this->makeRun($otherTeam);

        foreach ([$otherExecution, $foreign] as $run) {
            Livewire::test(CrewDetailPage::class, ['crew' => $this->crew])
                ->call('openShare', $run->id)
                ->assertNotFound();
        }
    }

    public function test_an_unfinished_run_has_no_share_button(): void
    {
        $this->execution->update(['status' => CrewExecutionStatus::Paused]);

        Livewire::test(CrewDetailPage::class, ['crew' => $this->crew])
            ->set('activeTab', 'executions')
            ->assertDontSeeHtml('openShare(');
    }

    /** @return array{Crew, CrewExecution} */
    private function makeRun(?Team $team = null): array
    {
        $team ??= $this->team;
        $agent = Agent::factory()->for($team)->create();
        $crew = Crew::factory()->for($team)->create([
            'coordinator_agent_id' => $agent->id,
            'qa_agent_id' => $agent->id,
        ]);
        $execution = CrewExecution::withoutGlobalScopes()->create([
            'team_id' => $team->id,
            'crew_id' => $crew->id,
            'goal' => 'Share from the page',
            'status' => CrewExecutionStatus::Completed,
            'config_snapshot' => [],
            'total_cost_credits' => 0,
            'coordinator_iterations' => 0,
            'delegation_depth' => 0,
        ]);

        return [$crew, $execution];
    }
}

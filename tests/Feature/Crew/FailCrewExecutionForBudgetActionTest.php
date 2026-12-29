<?php

declare(strict_types=1);

namespace Tests\Feature\Crew;

use App\Domain\Agent\Models\Agent;
use App\Domain\Crew\Actions\FailCrewExecutionForBudgetAction;
use App\Domain\Crew\Enums\CrewBudgetBlockReason;
use App\Domain\Crew\Enums\CrewExecutionStatus;
use App\Domain\Crew\Models\Crew;
use App\Domain\Crew\Models\CrewExecution;
use App\Domain\Crew\Services\CrewOrchestrator;
use App\Domain\Shared\Models\Team;
use App\Domain\Shared\Models\UserNotification;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use ReflectionMethod;
use Tests\TestCase;

class FailCrewExecutionForBudgetActionTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    private User $admin;

    private User $member;

    private Team $team;

    protected function setUp(): void
    {
        parent::setUp();

        $this->owner = User::factory()->create();
        $this->admin = User::factory()->create();
        $this->member = User::factory()->create();
        $this->team = Team::factory()->create(['owner_id' => $this->owner->id]);
        $this->team->users()->attach($this->owner->id, ['role' => 'owner']);
        $this->team->users()->attach($this->admin->id, ['role' => 'admin']);
        $this->team->users()->attach($this->member->id, ['role' => 'member']);
    }

    public function test_fails_the_run_and_notifies_creator_and_admins_once(): void
    {
        $creator = User::factory()->create();
        $execution = $this->makeExecution($creator, CrewExecutionStatus::Executing);
        $execution->update(['error_metadata' => ['kept' => 'yes']]);
        Bus::fake();

        $action = app(FailCrewExecutionForBudgetAction::class);

        $this->assertTrue($action->execute($execution, CrewBudgetBlockReason::TeamCreditsExhausted, ['balance' => 0]));

        $fresh = CrewExecution::withoutGlobalScopes()->findOrFail($execution->id);
        $this->assertSame(CrewExecutionStatus::Failed, $fresh->getAttribute('status'));
        $this->assertSame(CrewBudgetBlockReason::TeamCreditsExhausted->errorMessage(), $fresh->getAttribute('error_message'));
        $this->assertSame(
            ['kept' => 'yes', 'reason' => 'team_credits_exhausted', 'balance' => 0],
            $fresh->getAttribute('error_metadata'),
        );
        $this->assertNotNull($fresh->getAttribute('completed_at'));
        $this->assertTrue($fresh->stoppedByBudgetBlock());

        $notifications = UserNotification::query()->where('type', 'budget.exceeded')->get();
        $this->assertEqualsCanonicalizing(
            [$creator->id, $this->owner->id, $this->admin->id],
            $notifications->pluck('user_id')->all(),
        );
        $first = $notifications->firstOrFail();
        $this->assertSame("/crews/{$execution->crew_id}", $first->action_url);
        $this->assertSame($execution->id, data_get($first->data, 'crew_execution_id'));
        $this->assertSame('team_credits_exhausted', data_get($first->data, 'reason'));
        $this->assertDatabaseHas('activity_log', ['description' => 'crew.execution_failed', 'subject_id' => $execution->id]);

        $this->assertFalse($action->execute($execution, CrewBudgetBlockReason::TeamCreditsExhausted, ['balance' => 0]));
        $this->assertSame(3, UserNotification::query()->where('type', 'budget.exceeded')->count());
    }

    public function test_creator_who_is_owner_is_notified_once_and_paused_run_fails(): void
    {
        $execution = $this->makeExecution($this->owner, CrewExecutionStatus::Paused);
        Bus::fake();

        $this->assertTrue(app(FailCrewExecutionForBudgetAction::class)
            ->execute($execution, CrewBudgetBlockReason::ExperimentBudgetExceeded, ['spent' => 5, 'cap' => 5]));

        $this->assertEqualsCanonicalizing(
            [$this->owner->id, $this->admin->id],
            UserNotification::query()->where('type', 'budget.exceeded')->pluck('user_id')->all(),
        );
    }

    public function test_late_orchestrator_failure_after_a_budget_failure_sends_no_second_alert(): void
    {
        $execution = $this->makeExecution($this->owner, CrewExecutionStatus::Executing);
        $stale = CrewExecution::withoutGlobalScopes()->findOrFail($execution->id);
        Bus::fake();

        app(FailCrewExecutionForBudgetAction::class)
            ->execute($execution, CrewBudgetBlockReason::TeamCreditsExhausted);

        $orchestrator = app(CrewOrchestrator::class);
        (new ReflectionMethod($orchestrator, 'failExecution'))->invoke($orchestrator, $stale, 'late failure');

        $this->assertSame(0, UserNotification::query()->where('type', 'crew.execution.failed')->count());
        $this->assertSame(
            CrewBudgetBlockReason::TeamCreditsExhausted->errorMessage(),
            CrewExecution::withoutGlobalScopes()->findOrFail($execution->id)->getAttribute('error_message'),
        );
    }

    public function test_ended_run_is_left_alone(): void
    {
        $execution = $this->makeExecution($this->owner, CrewExecutionStatus::Completed);
        Bus::fake();

        $this->assertFalse(app(FailCrewExecutionForBudgetAction::class)
            ->execute($execution, CrewBudgetBlockReason::TeamCreditsExhausted, ['balance' => 0]));

        $this->assertSame(CrewExecutionStatus::Completed, $execution->fresh()?->status);
        $this->assertSame(0, UserNotification::query()->count());
    }

    private function makeExecution(User $creator, CrewExecutionStatus $status): CrewExecution
    {
        $agent = Agent::factory()->for($this->team)->create();
        $crew = Crew::factory()->for($this->team)->create([
            'user_id' => $creator->id,
            'coordinator_agent_id' => $agent->id,
            'qa_agent_id' => $agent->id,
        ]);

        return CrewExecution::create([
            'team_id' => $this->team->id,
            'crew_id' => $crew->id,
            'goal' => 'Stop on budget',
            'status' => $status,
            'config_snapshot' => [],
        ]);
    }
}

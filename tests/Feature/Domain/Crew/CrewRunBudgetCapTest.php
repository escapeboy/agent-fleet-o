<?php

namespace Tests\Feature\Domain\Crew;

use App\Domain\Agent\Models\Agent;
use App\Domain\Crew\Actions\ExecuteCrewAction;
use App\Domain\Crew\Enums\CrewExecutionStatus;
use App\Domain\Crew\Enums\CrewProcessType;
use App\Domain\Crew\Enums\CrewTaskStatus;
use App\Domain\Crew\Jobs\ExecuteCrewTaskJob;
use App\Domain\Crew\Models\Crew;
use App\Domain\Crew\Models\CrewExecution;
use App\Domain\Crew\Models\CrewTaskExecution;
use App\Domain\Crew\Services\CrewOrchestrator;
use App\Domain\Shared\Models\Team;
use App\Domain\Shared\Models\UserNotification;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Tests\TestCase;

class CrewRunBudgetCapTest extends TestCase
{
    use RefreshDatabase;

    private Team $team;

    private Agent $agent;

    private Crew $crew;

    protected function setUp(): void
    {
        parent::setUp();

        $user = User::factory()->create();
        $this->team = Team::create([
            'name' => 'Run Budget Test Team',
            'slug' => 'run-budget-test-'.uniqid(),
            'owner_id' => $user->id,
            'settings' => [],
        ]);

        $this->agent = Agent::factory()->create(['team_id' => $this->team->id]);
        $qa = Agent::factory()->create(['team_id' => $this->team->id]);
        $this->crew = Crew::factory()->create([
            'team_id' => $this->team->id,
            'user_id' => $user->id,
            'coordinator_agent_id' => $this->agent->id,
            'qa_agent_id' => $qa->id,
        ]);
    }

    public function test_execute_crew_copies_max_credits_per_run_to_execution(): void
    {
        Bus::fake();

        $this->crew->update(['max_credits_per_run' => 500]);
        $capped = app(ExecuteCrewAction::class)->execute(
            crew: $this->crew->fresh(),
            goal: 'Capped run',
            teamId: $this->team->id,
        );

        $this->assertSame(500, $capped->fresh()?->max_credits_per_run);

        $this->crew->update(['max_credits_per_run' => null]);
        $uncapped = app(ExecuteCrewAction::class)->execute(
            crew: $this->crew->fresh(),
            goal: 'Uncapped run',
            teamId: $this->team->id,
        );

        $this->assertNull($uncapped->fresh()?->max_credits_per_run);
    }

    public function test_task_validated_under_cap_dispatches_next_task(): void
    {
        Bus::fake();

        $execution = $this->makeExecution(1000, 100);
        $first = $this->makeTask($execution, 1, CrewTaskStatus::Validated);
        $second = $this->makeTask($execution, 2, CrewTaskStatus::Pending);

        app(CrewOrchestrator::class)->onTaskValidated($execution, $first);

        Bus::assertDispatched(ExecuteCrewTaskJob::class, fn (ExecuteCrewTaskJob $job) => $job->taskExecutionId === $second->id);
        $this->assertSame(CrewExecutionStatus::Executing, $execution->fresh()?->status);
    }

    public function test_task_validated_over_cap_dispatches_nothing_and_fails_with_budget_reason(): void
    {
        Bus::fake();

        $execution = $this->makeExecution(100, 150);
        $first = $this->makeTask($execution, 1, CrewTaskStatus::Validated);
        $second = $this->makeTask($execution, 2, CrewTaskStatus::Pending);

        app(CrewOrchestrator::class)->onTaskValidated($execution, $first);

        Bus::assertNotDispatched(ExecuteCrewTaskJob::class);
        $fresh = $this->reload($execution);
        $this->assertSame(CrewExecutionStatus::Failed, $fresh->getAttribute('status'));
        $this->assertStringContainsString('budget', (string) $fresh->getAttribute('error_message'));
        $this->assertSame('run_budget_exceeded', data_get($fresh->getAttribute('error_metadata'), 'reason'));
        $this->assertNotNull($fresh->getAttribute('completed_at'));
        $this->assertSame(CrewTaskStatus::Pending, $second->fresh()?->status);
    }

    public function test_task_rejected_over_cap_does_not_retry(): void
    {
        Bus::fake();

        $execution = $this->makeExecution(100, 150);
        $task = $this->makeTask($execution, 1, CrewTaskStatus::Completed);
        $task->update(['attempt_number' => 1, 'max_attempts' => 3]);

        app(CrewOrchestrator::class)->onTaskRejected($execution, $task->fresh());

        Bus::assertNotDispatched(ExecuteCrewTaskJob::class);
        $this->assertSame(1, $task->fresh()?->attempt_number);
        $fresh = $this->reload($execution);
        $this->assertSame(CrewExecutionStatus::Failed, $fresh->getAttribute('status'));
        $this->assertStringContainsString('budget', (string) $fresh->getAttribute('error_message'));
    }

    public function test_null_cap_leaves_dispatch_unchanged(): void
    {
        Bus::fake();

        $execution = $this->makeExecution(null, 1_000_000);
        $first = $this->makeTask($execution, 1, CrewTaskStatus::Validated);
        $second = $this->makeTask($execution, 2, CrewTaskStatus::Pending);

        app(CrewOrchestrator::class)->onTaskValidated($execution, $first);

        Bus::assertDispatched(ExecuteCrewTaskJob::class, fn (ExecuteCrewTaskJob $job) => $job->taskExecutionId === $second->id);
        $this->assertSame(CrewExecutionStatus::Executing, $execution->fresh()?->status);
    }

    public function test_reaching_the_run_cap_sends_one_failure_alert_and_no_budget_notice(): void
    {
        Bus::fake();

        $execution = $this->makeExecution(100, 150);
        $stale = $this->reload($execution);

        $execution->markRunBudgetExceeded();
        $stale->markRunBudgetExceeded();

        $alerts = UserNotification::withoutGlobalScopes()->where('type', 'crew.execution.failed')->get();
        $this->assertCount(1, $alerts);
        $this->assertSame('run_budget_exceeded', data_get($alerts->firstOrFail()->data, 'reason'));
        $this->assertSame(0, UserNotification::withoutGlobalScopes()->where('type', 'budget.exceeded')->count());
    }

    private function reload(CrewExecution $execution): CrewExecution
    {
        return CrewExecution::withoutGlobalScopes()->whereKey($execution->id)->firstOrFail();
    }

    private function makeExecution(?int $cap, int $spent): CrewExecution
    {
        return CrewExecution::create([
            'team_id' => $this->team->id,
            'crew_id' => $this->crew->id,
            'status' => CrewExecutionStatus::Executing,
            'goal' => 'Test run budget cap',
            'config_snapshot' => [
                'process_type' => CrewProcessType::Sequential->value,
            ],
            'total_cost_credits' => $spent,
            'max_credits_per_run' => $cap,
            'started_at' => now(),
        ]);
    }

    private function makeTask(CrewExecution $execution, int $order, CrewTaskStatus $status): CrewTaskExecution
    {
        return CrewTaskExecution::create([
            'crew_execution_id' => $execution->id,
            'agent_id' => $this->agent->id,
            'title' => "Task {$order}",
            'description' => "Task {$order} description",
            'status' => $status,
            'depends_on' => [],
            'sort_order' => $order,
        ]);
    }
}

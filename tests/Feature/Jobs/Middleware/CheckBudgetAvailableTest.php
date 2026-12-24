<?php

namespace Tests\Feature\Jobs\Middleware;

use App\Domain\Agent\Models\Agent;
use App\Domain\Budget\Models\CreditLedger;
use App\Domain\Crew\Enums\CrewExecutionStatus;
use App\Domain\Crew\Jobs\CoordinatorDecisionJob;
use App\Domain\Crew\Jobs\ExecuteCrewJob;
use App\Domain\Crew\Jobs\ExecuteCrewTaskJob;
use App\Domain\Crew\Jobs\ValidateCrewTaskJob;
use App\Domain\Crew\Models\Crew;
use App\Domain\Crew\Models\CrewExecution;
use App\Domain\Experiment\Models\Experiment;
use App\Domain\Shared\Models\Team;
use App\Jobs\Middleware\CheckBudgetAvailable;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class CheckBudgetAvailableTest extends TestCase
{
    use RefreshDatabase;

    private Team $team;

    private Experiment $experiment;

    protected function setUp(): void
    {
        parent::setUp();

        $user = User::factory()->create();
        $this->team = Team::create([
            'name' => 'Test Team',
            'slug' => 'test-team-budget',
            'owner_id' => $user->id,
            'settings' => [],
        ]);

        $this->experiment = Experiment::create([
            'team_id' => $this->team->id,
            'user_id' => $user->id,
            'title' => 'Test Experiment',
            'status' => 'scoring',
            'track' => 'growth',
            'budget_cap_credits' => 0,
            'budget_spent_credits' => 0,
        ]);
    }

    private function runMiddleware(object $job): bool
    {
        $called = false;
        (new CheckBudgetAvailable)->handle($job, function () use (&$called) {
            $called = true;
        });

        return $called;
    }

    private function makeJob(): object
    {
        return new class($this->experiment->id)
        {
            public string $experimentId;

            public function __construct(string $id)
            {
                $this->experimentId = $id;
            }
        };
    }

    public function test_allows_job_when_no_ledger_entries_exist(): void
    {
        // Community edition: no credits ever deposited — jobs must not be blocked
        $called = $this->runMiddleware($this->makeJob());

        $this->assertTrue($called, 'Job should proceed when no credit ledger entries exist (community install)');
    }

    public function test_blocks_job_when_balance_is_zero(): void
    {
        // Establish a purchase so the billing guard is active, then drain to zero.
        CreditLedger::create([
            'team_id' => $this->team->id,
            'user_id' => $this->experiment->user_id,
            'type' => 'purchase',
            'amount' => 10,
            'balance_after' => 10,
            'description' => 'Initial top-up',
        ]);
        CreditLedger::create([
            'team_id' => $this->team->id,
            'user_id' => $this->experiment->user_id,
            'experiment_id' => $this->experiment->id,
            'type' => 'deduction',
            'amount' => 10,
            'balance_after' => 0,
            'description' => 'Zero balance',
        ]);

        $called = $this->runMiddleware($this->makeJob());

        $this->assertFalse($called, 'Job should be blocked when balance is 0');
    }

    public function test_blocks_job_when_balance_is_negative(): void
    {
        // Establish a purchase so the billing guard is active, then overdraft.
        CreditLedger::create([
            'team_id' => $this->team->id,
            'user_id' => $this->experiment->user_id,
            'type' => 'purchase',
            'amount' => 5,
            'balance_after' => 5,
            'description' => 'Initial top-up',
        ]);
        CreditLedger::create([
            'team_id' => $this->team->id,
            'user_id' => $this->experiment->user_id,
            'experiment_id' => $this->experiment->id,
            'type' => 'deduction',
            'amount' => 10,
            'balance_after' => -5,
            'description' => 'Overdraft',
        ]);

        $called = $this->runMiddleware($this->makeJob());

        $this->assertFalse($called, 'Job should be blocked when balance is negative');
    }

    public function test_allows_job_when_balance_is_positive(): void
    {
        CreditLedger::create([
            'team_id' => $this->team->id,
            'user_id' => $this->experiment->user_id,
            'experiment_id' => $this->experiment->id,
            'type' => 'purchase',
            'amount' => 100,
            'balance_after' => 100,
            'description' => 'Top-up',
        ]);

        $called = $this->runMiddleware($this->makeJob());

        $this->assertTrue($called, 'Job should proceed when balance is positive');
    }

    public function test_allows_job_with_no_experiment_id(): void
    {
        $job = new class
        {
            public string $someOtherProp = 'value';
        };

        $called = $this->runMiddleware($job);

        $this->assertTrue($called, 'Job without experimentId property should always proceed');
    }

    private function makeCrewExecution(?Experiment $experiment): CrewExecution
    {
        $coordinator = Agent::factory()->create(['team_id' => $this->team->id]);
        $qa = Agent::factory()->create(['team_id' => $this->team->id]);
        $crew = Crew::factory()->create([
            'team_id' => $this->team->id,
            'user_id' => $this->experiment->user_id,
            'coordinator_agent_id' => $coordinator->id,
            'qa_agent_id' => $qa->id,
        ]);

        return CrewExecution::create([
            'team_id' => $this->team->id,
            'crew_id' => $crew->id,
            'experiment_id' => $experiment?->id,
            'goal' => 'Do the thing',
            'status' => 'executing',
            'config_snapshot' => [],
        ]);
    }

    private function makeCrewJob(string $crewExecutionId): object
    {
        return new class($crewExecutionId)
        {
            public function __construct(public readonly string $crewExecutionId) {}
        };
    }

    public function test_blocks_crew_job_when_linked_experiment_budget_cap_exceeded(): void
    {
        $this->experiment->update([
            'budget_cap_credits' => 50,
            'budget_spent_credits' => 50,
        ]);
        $execution = $this->makeCrewExecution($this->experiment);

        $this->assertFalse($this->runMiddleware($this->makeCrewJob($execution->id)));
    }

    public function test_blocks_crew_job_without_experiment_when_team_balance_is_zero(): void
    {
        CreditLedger::create([
            'team_id' => $this->team->id,
            'user_id' => $this->experiment->user_id,
            'type' => 'purchase',
            'amount' => 10,
            'balance_after' => 10,
            'description' => 'Initial top-up',
        ]);
        CreditLedger::create([
            'team_id' => $this->team->id,
            'user_id' => $this->experiment->user_id,
            'type' => 'deduction',
            'amount' => 10,
            'balance_after' => 0,
            'description' => 'Zero balance',
        ]);
        $execution = $this->makeCrewExecution(null);

        $this->assertFalse($this->runMiddleware($this->makeCrewJob($execution->id)));
    }

    public function test_allows_crew_job_with_uncapped_experiment(): void
    {
        $execution = $this->makeCrewExecution($this->experiment);

        $this->assertTrue($this->runMiddleware($this->makeCrewJob($execution->id)));
    }

    public function test_allows_crew_job_without_experiment_on_self_hosted(): void
    {
        $execution = $this->makeCrewExecution(null);

        $this->assertTrue($this->runMiddleware($this->makeCrewJob($execution->id)));
    }

    public function test_allows_crew_job_with_unknown_execution(): void
    {
        $this->assertTrue($this->runMiddleware($this->makeCrewJob((string) Str::uuid7())));
    }

    public function test_blocks_crew_job_and_fails_execution_when_run_cap_reached(): void
    {
        $execution = $this->makeCrewExecution(null);
        $execution->update(['max_credits_per_run' => 100, 'total_cost_credits' => 100]);

        $this->assertFalse($this->runMiddleware($this->makeCrewJob($execution->id)));

        $fresh = CrewExecution::withoutGlobalScopes()->whereKey($execution->id)->firstOrFail();
        $this->assertSame(CrewExecutionStatus::Failed, $fresh->getAttribute('status'));
        $this->assertSame('run_budget_exceeded', data_get($fresh->getAttribute('error_metadata'), 'reason'));
        $this->assertStringContainsString('budget', (string) $fresh->getAttribute('error_message'));
    }

    public function test_allows_crew_job_under_run_cap_and_with_null_cap(): void
    {
        $under = $this->makeCrewExecution(null);
        $under->update(['max_credits_per_run' => 100, 'total_cost_credits' => 99]);

        $this->assertTrue($this->runMiddleware($this->makeCrewJob($under->id)));
        $this->assertSame(CrewExecutionStatus::Executing, $under->fresh()?->status);

        $uncapped = $this->makeCrewExecution(null);
        $uncapped->update(['max_credits_per_run' => null, 'total_cost_credits' => 1_000_000]);

        $this->assertTrue($this->runMiddleware($this->makeCrewJob($uncapped->id)));
        $this->assertSame(CrewExecutionStatus::Executing, $uncapped->fresh()?->status);
    }

    public function test_blocks_job_when_experiment_budget_cap_exceeded(): void
    {
        $this->experiment->update([
            'budget_cap_credits' => 50,
            'budget_spent_credits' => 60,
        ]);

        $called = $this->runMiddleware($this->makeJob());

        $this->assertFalse($called, 'Job should be blocked when experiment budget cap is exceeded');
    }

    /** @return array<string, array{class-string, string}> */
    public static function crewJobs(): array
    {
        return [
            'execute crew' => [ExecuteCrewJob::class, 'planning'],
            'execute task' => [ExecuteCrewTaskJob::class, 'executing'],
            'validate task' => [ValidateCrewTaskJob::class, 'executing'],
            'coordinator decision' => [CoordinatorDecisionJob::class, 'executing'],
        ];
    }

    /** @param  class-string  $class */
    private function makeRealJob(string $class, CrewExecution $execution): object
    {
        return match ($class) {
            ExecuteCrewTaskJob::class, ValidateCrewTaskJob::class => new $class($execution->id, (string) Str::uuid7(), $this->team->id),
            default => new $class($execution->id, $this->team->id),
        };
    }

    private function addLedgerEntry(string $type, int $amount, int $balanceAfter): void
    {
        CreditLedger::create([
            'team_id' => $this->team->id,
            'user_id' => $this->experiment->user_id,
            'type' => $type,
            'amount' => $amount,
            'balance_after' => $balanceAfter,
            'description' => $type,
        ]);
    }

    private function drainCredits(): void
    {
        $this->addLedgerEntry('purchase', 10, 10);
        $this->addLedgerEntry('deduction', 10, 0);
    }

    private function reloadExecution(CrewExecution $execution): CrewExecution
    {
        return CrewExecution::withoutGlobalScopes()->whereKey($execution->id)->firstOrFail();
    }

    /** @param  class-string  $class */
    #[DataProvider('crewJobs')]
    public function test_zero_balance_fails_the_crew_run(string $class, string $status): void
    {
        $this->drainCredits();
        $execution = $this->makeCrewExecution(null);
        $execution->update(['status' => $status]);
        Bus::fake();

        $this->assertFalse($this->runMiddleware($this->makeRealJob($class, $execution)));

        $fresh = $this->reloadExecution($execution);
        $this->assertSame(CrewExecutionStatus::Failed, $fresh->getAttribute('status'));
        $this->assertSame('team_credits_exhausted', data_get($fresh->getAttribute('error_metadata'), 'reason'));
        $this->assertSame(0, data_get($fresh->getAttribute('error_metadata'), 'balance'));
        $this->assertStringContainsString('credits', (string) $fresh->getAttribute('error_message'));
        $this->assertNotNull($fresh->getAttribute('completed_at'));
    }

    /** @param  class-string  $class */
    #[DataProvider('crewJobs')]
    public function test_spent_experiment_cap_fails_the_crew_run(string $class, string $status): void
    {
        $this->experiment->update(['budget_cap_credits' => 50, 'budget_spent_credits' => 60]);
        $execution = $this->makeCrewExecution($this->experiment);
        $execution->update(['status' => $status]);
        Bus::fake();

        $this->assertFalse($this->runMiddleware($this->makeRealJob($class, $execution)));

        $fresh = $this->reloadExecution($execution);
        $this->assertSame(CrewExecutionStatus::Failed, $fresh->getAttribute('status'));
        $this->assertSame('experiment_budget_exceeded', data_get($fresh->getAttribute('error_metadata'), 'reason'));
        $this->assertSame(60, data_get($fresh->getAttribute('error_metadata'), 'spent'));
        $this->assertSame(50, data_get($fresh->getAttribute('error_metadata'), 'cap'));
    }

    /** @return array<string, array{string}> */
    public static function endedStatuses(): array
    {
        return [
            'completed' => ['completed'],
            'failed' => ['failed'],
            'terminated' => ['terminated'],
        ];
    }

    #[DataProvider('endedStatuses')]
    public function test_ended_runs_keep_status_and_message(string $status): void
    {
        $this->drainCredits();
        $execution = $this->makeCrewExecution(null);
        $execution->update(['status' => $status, 'error_message' => 'Original message']);
        Bus::fake();

        $this->assertFalse($this->runMiddleware($this->makeCrewJob($execution->id)));

        $fresh = $this->reloadExecution($execution);
        $this->assertSame($status, $fresh->getRawOriginal('status'));
        $this->assertSame('Original message', $fresh->getAttribute('error_message'));
        $this->assertNull($fresh->getAttribute('error_metadata'));
    }

    public function test_crew_run_is_untouched_when_budget_is_available(): void
    {
        $execution = $this->makeCrewExecution($this->experiment);

        // No purchased credits.
        $this->addLedgerEntry('deduction', 10, 0);
        $this->assertTrue($this->runMiddleware($this->makeCrewJob($execution->id)));

        // Positive balance.
        $this->addLedgerEntry('purchase', 100, 100);
        $this->assertTrue($this->runMiddleware($this->makeCrewJob($execution->id)));

        $this->assertSame(CrewExecutionStatus::Executing, $this->reloadExecution($execution)->getAttribute('status'));
    }

    public function test_experiment_job_leaves_crew_runs_unchanged(): void
    {
        $this->experiment->update(['budget_cap_credits' => 50, 'budget_spent_credits' => 50]);
        $execution = $this->makeCrewExecution($this->experiment);

        $this->assertFalse($this->runMiddleware($this->makeJob()));
        $this->assertSame(CrewExecutionStatus::Executing, $this->reloadExecution($execution)->getAttribute('status'));
    }
}

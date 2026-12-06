<?php

namespace Tests\Feature\Jobs\Middleware;

use App\Domain\Agent\Models\Agent;
use App\Domain\Budget\Models\CreditLedger;
use App\Domain\Crew\Enums\CrewExecutionStatus;
use App\Domain\Crew\Models\Crew;
use App\Domain\Crew\Models\CrewExecution;
use App\Domain\Experiment\Models\Experiment;
use App\Domain\Shared\Models\Team;
use App\Jobs\Middleware\CheckBudgetAvailable;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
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
}

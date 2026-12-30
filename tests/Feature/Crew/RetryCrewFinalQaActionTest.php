<?php

declare(strict_types=1);

namespace Tests\Feature\Crew;

use App\Domain\Agent\Models\Agent;
use App\Domain\Budget\Models\CreditLedger;
use App\Domain\Crew\Actions\RetryCrewFinalQaAction;
use App\Domain\Crew\Actions\SynthesizeResultAction;
use App\Domain\Crew\Actions\ValidateTaskOutputAction;
use App\Domain\Crew\Enums\CrewExecutionStatus;
use App\Domain\Crew\Enums\CrewTaskStatus;
use App\Domain\Crew\Exceptions\InvalidCrewExecutionStateException;
use App\Domain\Crew\Jobs\RetryCrewFinalQaJob;
use App\Domain\Crew\Models\Crew;
use App\Domain\Crew\Models\CrewExecution;
use App\Domain\Crew\Models\CrewTaskExecution;
use App\Domain\Experiment\Enums\ExperimentStatus;
use App\Domain\Experiment\Models\Experiment;
use App\Domain\Shared\Models\Team;
use App\Models\User;
use Closure;
use Illuminate\Contracts\Bus\Dispatcher;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Sleep;
use Mockery;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class RetryCrewFinalQaActionTest extends TestCase
{
    use RefreshDatabase;

    private Team $team;

    private Agent $agent;

    private int $qaCalls = 0;

    protected function setUp(): void
    {
        parent::setUp();

        $user = User::factory()->create();
        $this->team = Team::factory()->create(['owner_id' => $user->id]);
        $user->update(['current_team_id' => $this->team->id]);
        $this->actingAs($user);
        $this->agent = Agent::factory()->for($this->team)->create();

        Sleep::fake();
        Bus::fake();

        $synth = Mockery::mock(SynthesizeResultAction::class);
        $synth->shouldNotReceive('execute');
        $this->app->instance(SynthesizeResultAction::class, $synth);
    }

    public function test_execute_claims_the_run_and_dispatches_once(): void
    {
        $execution = $this->makeExecution();

        app(RetryCrewFinalQaAction::class)->execute($execution);

        $claim = $this->metadata($execution)['qa_retry'];
        $this->assertNotEmpty($claim['token']);
        $this->assertNotEmpty($claim['requested_at']);
        $this->assertArrayHasKey('qa_error', $this->metadata($execution));
        $this->assertTrue(app(RetryCrewFinalQaAction::class)->isPending($execution->refresh()));
        $this->assertFalse(app(RetryCrewFinalQaAction::class)->canRetry($execution));

        $this->assertRefused($execution);
        Bus::assertDispatchedTimes(RetryCrewFinalQaJob::class, 1);
        Bus::assertDispatched(
            RetryCrewFinalQaJob::class,
            fn (RetryCrewFinalQaJob $job) => $job->crewExecutionId === $execution->id
                && $job->token === $claim['token']
                && $job->teamId === $this->team->id,
        );
    }

    public function test_an_expired_claim_can_be_replaced(): void
    {
        $execution = $this->makeExecution();
        app(RetryCrewFinalQaAction::class)->execute($execution);
        $first = $this->metadata($execution)['qa_retry']['token'];

        $this->travel(16)->minutes();

        $this->assertTrue(app(RetryCrewFinalQaAction::class)->canRetry($execution->refresh()));
        app(RetryCrewFinalQaAction::class)->execute($execution);

        $this->assertNotSame($first, $this->metadata($execution)['qa_retry']['token']);
        Bus::assertDispatchedTimes(RetryCrewFinalQaJob::class, 2);
    }

    public function test_a_claim_does_not_expire_while_a_delayed_check_runs(): void
    {
        $execution = $this->makeExecution();
        $job = $this->claim($execution);
        $this->bindQa(function () use ($execution): array {
            $this->travel(9)->minutes();
            $this->assertTrue(app(RetryCrewFinalQaAction::class)->isPending($execution->refresh()));
            $this->assertRefused($execution);

            return $this->qaResult(0.8);
        });

        $this->travel(14)->minutes();
        $this->work($job);

        $this->assertSame(1, $this->qaCalls);
        $this->assertSame(0.8, $execution->refresh()->quality_score);
        $this->assertSame(['other' => 'kept'], $this->metadata($execution));
    }

    public function test_a_failed_dispatch_releases_the_claim(): void
    {
        $execution = $this->makeExecution();
        $dispatcher = Mockery::mock(Dispatcher::class);
        $dispatcher->shouldReceive('dispatch')->once()->andThrow(new \RuntimeException('queue down'));
        $this->app->instance(Dispatcher::class, $dispatcher);

        try {
            app(RetryCrewFinalQaAction::class)->execute($execution);
            $this->fail('Expected the dispatch error');
        } catch (\RuntimeException $e) {
            $this->assertSame('queue down', $e->getMessage());
        }

        $this->assertArrayNotHasKey('qa_retry', $this->metadata($execution));
        $this->assertTrue(app(RetryCrewFinalQaAction::class)->canRetry($execution->refresh()));
    }

    public function test_successful_check_saves_the_score_and_nothing_else_changes(): void
    {
        $execution = $this->makeExecution();
        $task = CrewTaskExecution::create([
            'crew_execution_id' => $execution->id,
            'agent_id' => $this->agent->id,
            'title' => 'Draft',
            'description' => 'Work',
            'status' => CrewTaskStatus::Validated,
            'input_context' => [],
            'output' => ['result' => 'draft'],
            'depends_on' => [],
            'attempt_number' => 1,
            'max_attempts' => 3,
            'sort_order' => 0,
        ]);
        $before = $execution->refresh()->getAttributes();
        $taskBefore = $task->refresh()->getAttributes();
        $job = $this->claim($execution);
        $this->bindQa(fn (): array => $this->qaResult(0.8));

        $this->work($job);

        $execution->refresh();
        $this->assertSame(1, $this->qaCalls);
        $this->assertSame(0.8, $execution->quality_score);
        $this->assertSame(['other' => 'kept'], $this->metadata($execution));
        $this->assertSame(CrewExecutionStatus::Completed, $execution->status);
        $this->assertSame($before['final_output'], $execution->getAttributes()['final_output']);
        $this->assertSame($before['completed_at'], $execution->getAttributes()['completed_at']);
        $this->assertSame($taskBefore, $task->refresh()->getAttributes());
        $this->assertSame(1, CrewTaskExecution::query()->where('crew_execution_id', $execution->id)->count());
    }

    public function test_repeated_failure_keeps_the_marker_and_allows_another_retry(): void
    {
        $execution = $this->makeExecution();
        $job = $this->claim($execution);
        $this->bindQa(function (): array {
            throw new \RuntimeException('still down');
        });

        $this->work($job);

        $execution->refresh();
        $this->assertSame(2, $this->qaCalls);
        $this->assertSame(CrewExecutionStatus::Completed, $execution->status);
        $this->assertNull($execution->quality_score);
        $this->assertSame('still down', $this->metadata($execution)['qa_error']['message']);
        $this->assertSame('kept', $this->metadata($execution)['other']);
        $this->assertArrayNotHasKey('qa_retry', $this->metadata($execution));

        app(RetryCrewFinalQaAction::class)->execute($execution);
        Bus::assertDispatchedTimes(RetryCrewFinalQaJob::class, 2);
    }

    /** @return array<string, array{Closure}> */
    public static function refusals(): array
    {
        $run = fn (array $attributes) => [function (self $test, CrewExecution $execution) use ($attributes): void {
            $execution->forceFill($attributes)->save();
        }];

        return [
            'failed run' => $run(['status' => CrewExecutionStatus::Failed]),
            'executing run' => $run(['status' => CrewExecutionStatus::Executing]),
            'no qa error' => $run(['error_metadata' => ['other' => 'kept']]),
            'no final output' => $run(['final_output' => null]),
            'credit cap reached' => $run(['max_credits_per_run' => 10, 'total_cost_credits' => 10]),
            'no team credits' => [fn (self $test) => $test->exhaustCredits()],
            'halted team' => [fn (self $test) => $test->haltTeam()],
            'killed experiment' => [fn (self $test, CrewExecution $execution) => $test->linkKilledExperiment($execution)],
            'missing qa agent' => $run(['config_snapshot' => [
                'qa_agent' => ['id' => '01900000-0000-7000-8000-000000000000'],
            ]]),
        ];
    }

    #[DataProvider('refusals')]
    public function test_refuses_and_writes_nothing(Closure $arrange): void
    {
        $execution = $this->makeExecution();
        $arrange($this, $execution);
        $before = $execution->refresh()->getAttributes();

        $this->assertRefused($execution);

        $this->assertSame($before, $execution->refresh()->getAttributes());
        Bus::assertNotDispatched(RetryCrewFinalQaJob::class);
    }

    /** @return array<string, array{Closure}> */
    public static function blockedAfterClick(): array
    {
        return [
            'halted team' => [fn (self $test) => $test->haltTeam()],
            'no team credits' => [fn (self $test) => $test->exhaustCredits()],
        ];
    }

    #[DataProvider('blockedAfterClick')]
    public function test_worker_releases_the_claim_without_a_qa_call_when_blocked(Closure $arrange): void
    {
        $execution = $this->makeExecution();
        $job = $this->claim($execution);
        $arrange($this);
        $this->bindQa(fn (): array => $this->qaResult(0.8));

        $this->work($job);

        $this->assertSame(0, $this->qaCalls);
        $this->assertNull($execution->refresh()->quality_score);
        $this->assertArrayHasKey('qa_error', $this->metadata($execution));
        $this->assertArrayNotHasKey('qa_retry', $this->metadata($execution));
    }

    public function test_job_with_an_outdated_token_does_nothing(): void
    {
        $execution = $this->makeExecution();
        $this->claim($execution);
        $before = $execution->refresh()->getAttributes();
        $this->bindQa(fn (): array => $this->qaResult(0.8));

        $job = new RetryCrewFinalQaJob($execution->id, 'outdated', $this->team->id);
        $this->work($job);
        $job->failed(new \RuntimeException('boom'));

        $this->assertSame(0, $this->qaCalls);
        $this->assertSame($before, $execution->refresh()->getAttributes());
    }

    public function test_result_is_discarded_when_the_claim_was_removed_during_the_call(): void
    {
        $execution = $this->makeExecution();
        $job = $this->claim($execution);
        $this->bindQa(function () use ($execution): array {
            $execution->forceFill(['error_metadata' => ['other' => 'changed']])->save();

            return $this->qaResult(0.8);
        });

        $this->work($job);

        $this->assertSame(1, $this->qaCalls);
        $this->assertNull($execution->refresh()->quality_score);
        $this->assertSame(['other' => 'changed'], $this->metadata($execution));
    }

    public function test_failed_job_releases_its_claim(): void
    {
        $execution = $this->makeExecution();
        $job = $this->claim($execution);

        $job->failed(new \RuntimeException('boom'));

        $this->assertArrayNotHasKey('qa_retry', $this->metadata($execution));
        $this->assertArrayHasKey('qa_error', $this->metadata($execution));
    }

    public function exhaustCredits(): void
    {
        foreach ([['purchase', 10], ['deduction', 0]] as [$type, $balanceAfter]) {
            CreditLedger::create([
                'team_id' => $this->team->id,
                'user_id' => $this->team->owner_id,
                'type' => $type,
                'amount' => 10,
                'balance_after' => $balanceAfter,
                'description' => $type,
            ]);
        }
    }

    public function haltTeam(): void
    {
        $this->team->forceFill(['agents_halted_at' => now()])->save();
    }

    public function linkKilledExperiment(CrewExecution $execution): void
    {
        $experiment = Experiment::factory()->create([
            'team_id' => $this->team->id,
            'status' => ExperimentStatus::Killed,
        ]);
        $execution->forceFill(['experiment_id' => $experiment->id])->save();
    }

    private function claim(CrewExecution $execution): RetryCrewFinalQaJob
    {
        app(RetryCrewFinalQaAction::class)->execute($execution);

        return new RetryCrewFinalQaJob(
            $execution->id,
            $this->metadata($execution)['qa_retry']['token'],
            $this->team->id,
        );
    }

    private function work(RetryCrewFinalQaJob $job): void
    {
        $job->handle(app(RetryCrewFinalQaAction::class));
    }

    private function bindQa(Closure $behaviour): void
    {
        $validator = Mockery::mock(ValidateTaskOutputAction::class);
        $validator->shouldReceive('execute')->andReturnUsing(function () use ($behaviour) {
            $this->qaCalls++;

            return $behaviour();
        });
        $this->app->instance(ValidateTaskOutputAction::class, $validator);
    }

    /** @return array<string, mixed> */
    private function qaResult(float $score): array
    {
        return ['passed' => true, 'score' => $score, 'feedback' => 'fb', 'issues' => [], 'unverified' => []];
    }

    /** @return array<string, mixed> */
    private function metadata(CrewExecution $execution): array
    {
        return (array) CrewExecution::withoutGlobalScopes()->findOrFail($execution->id)->getAttribute('error_metadata');
    }

    private function assertRefused(CrewExecution $execution): void
    {
        try {
            app(RetryCrewFinalQaAction::class)->execute($execution);
            $this->fail('Expected InvalidCrewExecutionStateException');
        } catch (InvalidCrewExecutionStateException $e) {
            $this->assertNotSame('', $e->getMessage());
        }
    }

    private function makeExecution(): CrewExecution
    {
        $crew = Crew::factory()->for($this->team)->create([
            'coordinator_agent_id' => $this->agent->id,
            'qa_agent_id' => $this->agent->id,
        ]);

        return CrewExecution::create([
            'team_id' => $this->team->id,
            'crew_id' => $crew->id,
            'goal' => 'Check the result again',
            'status' => CrewExecutionStatus::Completed,
            'config_snapshot' => ['process_type' => 'sequential', 'qa_agent' => ['id' => $this->agent->id]],
            'final_output' => ['result' => 'final'],
            'error_metadata' => ['qa_error' => ['message' => 'timeout'], 'other' => 'kept'],
            'total_cost_credits' => 0,
            'coordinator_iterations' => 0,
            'delegation_depth' => 0,
            'completed_at' => now(),
        ]);
    }
}

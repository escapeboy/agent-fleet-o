<?php

namespace Tests\Feature\Domain\Agent;

use App\Domain\Agent\Actions\ExecuteAgentAction;
use App\Domain\Agent\Enums\AgentStatus;
use App\Domain\Agent\Jobs\RunAgentTaskJob;
use App\Domain\Agent\Models\Agent;
use App\Domain\Agent\Models\AgentExecution;
use App\Domain\Budget\Enums\LedgerType;
use App\Domain\Budget\Models\CreditLedger;
use App\Domain\Shared\Models\Team;
use App\Infrastructure\AI\Contracts\AiGatewayInterface;
use App\Infrastructure\AI\DTOs\AiResponseDTO;
use App\Infrastructure\AI\DTOs\AiUsageDTO;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Mockery;
use Mockery\MockInterface;
use Tests\TestCase;

class RunAgentTaskJobTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private Team $team;

    private Agent $agent;

    /** @var MockInterface&AiGatewayInterface */
    private MockInterface $gateway;

    protected function setUp(): void
    {
        parent::setUp();

        Cache::flush();

        $this->user = User::factory()->create();
        $this->team = Team::create([
            'name' => 'Run Task Job Team',
            'slug' => 'run-task-job-'.uniqid(),
            'owner_id' => $this->user->id,
            'settings' => [],
        ]);
        $this->user->update(['current_team_id' => $this->team->id]);
        $this->team->users()->attach($this->user->id, ['role' => 'owner']);

        CreditLedger::withoutGlobalScopes()->create([
            'team_id' => $this->team->id,
            'user_id' => $this->user->id,
            'type' => LedgerType::Purchase,
            'amount' => 100000,
            'balance_after' => 100000,
            'description' => 'Test credit',
        ]);

        /** @var MockInterface&AiGatewayInterface $gateway */
        $gateway = Mockery::mock(AiGatewayInterface::class);
        $gateway->shouldReceive('estimateCost')->andReturn(0)->byDefault();
        $this->gateway = $gateway;
        $this->app->instance(AiGatewayInterface::class, $gateway);

        $this->agent = Agent::factory()->create([
            'team_id' => $this->team->id,
            'provider' => 'anthropic',
            'model' => 'claude-sonnet-4-5',
            'config' => [],
        ]);
    }

    /**
     * A job whose lock is held, as the page leaves it after dispatching.
     */
    private function queuedJob(): RunAgentTaskJob
    {
        $lock = Cache::lock(RunAgentTaskJob::lockKey($this->agent->id, $this->user->id), 900);
        $this->assertTrue($lock->get());

        return new RunAgentTaskJob(
            $this->agent->id,
            $this->team->id,
            $this->user->id,
            'Summarise the news',
            'run-1',
            $lock->owner(),
        );
    }

    private function lockIsFree(): bool
    {
        $lock = Cache::lock(RunAgentTaskJob::lockKey($this->agent->id, $this->user->id), 900);
        $free = $lock->get();
        if ($free) {
            $lock->release();
        }

        return $free;
    }

    private function storedResult(): mixed
    {
        return Cache::get(RunAgentTaskJob::resultKey('run-1'));
    }

    private function gatewayMustNotBeCalled(): void
    {
        $this->gateway->shouldNotReceive('complete');
        $this->gateway->shouldNotReceive('stream');
    }

    public function test_handle_records_execution_and_releases_lock(): void
    {
        $response = new AiResponseDTO(
            content: 'ok',
            parsedOutput: null,
            usage: new AiUsageDTO(promptTokens: 1, completionTokens: 1, costCredits: 0),
            provider: 'anthropic',
            model: 'claude-sonnet-4-5',
            latencyMs: 10,
        );
        $this->gateway->shouldReceive('complete')->andReturn($response);
        $this->gateway->shouldReceive('stream')->andReturn($response);

        $this->queuedJob()->handle(app(ExecuteAgentAction::class));

        $execution = AgentExecution::withoutGlobalScopes()->where('agent_id', $this->agent->id)->sole();
        $this->assertSame('completed', $execution->status, (string) $execution->error_message);
        $this->assertSame('Summarise the news', $execution->input['task'] ?? null);
        $this->assertSame($this->user->id, $execution->triggered_by_user_id);
        $this->assertSame(['execution_id' => $execution->id], $this->storedResult());
        $this->assertTrue($this->lockIsFree());
    }

    public function test_team_halted_after_queueing_does_not_run(): void
    {
        $this->gatewayMustNotBeCalled();
        $job = $this->queuedJob();
        $this->team->update(['agents_halted_at' => now()]);

        $job->handle(app(ExecuteAgentAction::class));

        $this->assertSame(['message' => RunAgentTaskJob::HALTED_MESSAGE], $this->storedResult());
        $this->assertSame(0, AgentExecution::withoutGlobalScopes()->count());
        $this->assertTrue($this->lockIsFree());
    }

    public function test_agent_deleted_after_queueing_does_not_run(): void
    {
        $this->gatewayMustNotBeCalled();
        $job = $this->queuedJob();
        $this->agent->delete();

        $job->handle(app(ExecuteAgentAction::class));

        $this->assertSame(['message' => RunAgentTaskJob::MISSING_AGENT_MESSAGE], $this->storedResult());
        $this->assertSame(0, AgentExecution::withoutGlobalScopes()->count());
        $this->assertTrue($this->lockIsFree());
    }

    public function test_agent_disabled_after_queueing_gives_failed_execution(): void
    {
        $this->gatewayMustNotBeCalled();
        $job = $this->queuedJob();
        $this->agent->update(['status' => AgentStatus::Disabled]);

        $job->handle(app(ExecuteAgentAction::class));

        $execution = AgentExecution::withoutGlobalScopes()->where('agent_id', $this->agent->id)->sole();
        $this->assertSame('failed', $execution->status);
        $this->assertSame(ExecuteAgentAction::DISABLED_ERROR, $execution->error_message);
        $this->assertSame(['execution_id' => $execution->id], $this->storedResult());
        $this->assertTrue($this->lockIsFree());
    }

    public function test_unexpected_exception_stores_generic_message(): void
    {
        /** @var MockInterface&ExecuteAgentAction $action */
        $action = Mockery::mock(ExecuteAgentAction::class);
        $action->shouldReceive('execute')->once()->andThrow(new \RuntimeException('secret detail'));

        $this->queuedJob()->handle($action);

        $this->assertSame(['message' => RunAgentTaskJob::FAILED_MESSAGE], $this->storedResult());
        $this->assertTrue($this->lockIsFree());
    }

    public function test_failed_stores_generic_message_and_releases_lock(): void
    {
        $this->queuedJob()->failed(new \RuntimeException('secret detail'));

        $this->assertSame(['message' => RunAgentTaskJob::FAILED_MESSAGE], $this->storedResult());
        $this->assertTrue($this->lockIsFree());
    }

    public function test_failed_does_not_overwrite_a_stored_result(): void
    {
        $job = $this->queuedJob();
        Cache::put(RunAgentTaskJob::resultKey('run-1'), ['execution_id' => 'kept'], 3600);

        $job->failed(new \RuntimeException('late'));

        $this->assertSame(['execution_id' => 'kept'], $this->storedResult());
    }

    public function test_job_with_old_lock_owner_keeps_newer_lock(): void
    {
        $job = $this->queuedJob();
        $key = RunAgentTaskJob::lockKey($this->agent->id, $this->user->id);
        Cache::lock($key)->forceRelease();
        $this->assertTrue(Cache::lock($key, 900)->get());

        $job->failed(new \RuntimeException('late'));

        $this->assertFalse($this->lockIsFree());
    }
}

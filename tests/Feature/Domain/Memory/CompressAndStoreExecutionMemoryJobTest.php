<?php

namespace Tests\Feature\Domain\Memory;

use App\Domain\Agent\Models\Agent;
use App\Domain\Agent\Models\AgentExecution;
use App\Domain\Memory\Actions\RetrieveRelevantMemoriesAction;
use App\Domain\Memory\Actions\StoreMemoryAction;
use App\Domain\Memory\Jobs\CompressAndStoreExecutionMemoryJob;
use App\Domain\Shared\Models\Team;
use App\Infrastructure\AI\Contracts\AiGatewayInterface;
use App\Infrastructure\AI\DTOs\AiRequestDTO;
use App\Infrastructure\AI\DTOs\AiResponseDTO;
use App\Infrastructure\AI\DTOs\AiUsageDTO;
use App\Infrastructure\AI\Exceptions\DataClassificationException;
use App\Infrastructure\AI\Services\ProviderResolver;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Mockery;
use Tests\TestCase;

class CompressAndStoreExecutionMemoryJobTest extends TestCase
{
    use RefreshDatabase;

    private Team $team;

    private Agent $agent;

    protected function setUp(): void
    {
        parent::setUp();

        $user = User::factory()->create();
        $this->team = Team::create([
            'name' => 'Test Team',
            'slug' => 'test-team',
            'owner_id' => $user->id,
            'settings' => [],
        ]);
        $user->update(['current_team_id' => $this->team->id]);
        $this->team->users()->attach($user, ['role' => 'owner']);

        $this->agent = Agent::factory()->create([
            'team_id' => $this->team->id,
            'provider' => 'anthropic',
            'model' => 'claude-sonnet-4-5-20250929',
        ]);
    }

    public function test_local_cli_agent_skips_gateway_and_stores_raw_memory(): void
    {
        $this->agent->update(['provider' => 'claude-code-vps', 'model' => 'sonnet']);
        $rawOutput = 'Local agent fixed the failing build.';
        $execution = $this->makeExecution('completed', ['result' => $rawOutput]);

        $gateway = Mockery::mock(AiGatewayInterface::class);
        $gateway->shouldNotReceive('complete');

        $store = Mockery::mock(StoreMemoryAction::class);
        $store->shouldReceive('execute')
            ->once()
            ->withArgs(function ($teamId, $agentId, $content, $sourceType, $projectId, $sourceId, $metadata) use ($rawOutput) {
                return str_contains($content, $rawOutput)
                    && $agentId === $this->agent->id
                    && $sourceType === 'execution'
                    && ($metadata['auto_captured'] ?? null) === true
                    && ($metadata['compressed'] ?? null) === false;
            })
            ->andReturn([]);

        $retrieve = Mockery::mock(RetrieveRelevantMemoriesAction::class);
        $retrieve->shouldReceive('execute')->andReturn([]);

        $this->runJob($execution, $gateway, $store, $retrieve);
    }

    public function test_local_cli_agent_output_is_truncated(): void
    {
        $this->agent->update(['provider' => 'claude-code', 'model' => 'sonnet']);
        $execution = $this->makeExecution('completed', str_repeat('a', CompressAndStoreExecutionMemoryJob::MAX_RAW_MEMORY_CHARS + 500));

        $gateway = Mockery::mock(AiGatewayInterface::class);
        $gateway->shouldNotReceive('complete');

        $capturedContent = null;
        $store = Mockery::mock(StoreMemoryAction::class);
        $store->shouldReceive('execute')
            ->once()
            ->withArgs(function ($teamId, $agentId, $content) use (&$capturedContent) {
                $capturedContent = $content;

                return true;
            })
            ->andReturn([]);

        $retrieve = Mockery::mock(RetrieveRelevantMemoriesAction::class);
        $retrieve->shouldReceive('execute')->andReturn([]);

        $this->runJob($execution, $gateway, $store, $retrieve);

        $this->assertNotNull($capturedContent);
        $this->assertLessThanOrEqual(CompressAndStoreExecutionMemoryJob::MAX_RAW_MEMORY_CHARS, mb_strlen($capturedContent));
    }

    public function test_skips_summary_when_resolved_provider_is_local(): void
    {
        // provider/model columns are NOT NULL; empty strings mean "not set".
        $this->agent->update(['provider' => '', 'model' => '']);
        $rawOutput = 'Resolved-local agent output.';
        $execution = $this->makeExecution('completed', ['result' => $rawOutput]);

        $resolver = Mockery::mock(ProviderResolver::class);
        $resolver->shouldReceive('resolve')->andReturn(['provider' => 'claude-code', 'model' => 'x']);

        $gateway = Mockery::mock(AiGatewayInterface::class);
        $gateway->shouldNotReceive('complete');

        $store = Mockery::mock(StoreMemoryAction::class);
        $store->shouldReceive('execute')
            ->once()
            ->withArgs(function ($teamId, $agentId, $content, $sourceType, $projectId, $sourceId, $metadata) use ($rawOutput) {
                return str_contains($content, $rawOutput)
                    && ($metadata['compressed'] ?? null) === false;
            })
            ->andReturn([]);

        $retrieve = Mockery::mock(RetrieveRelevantMemoriesAction::class);
        $retrieve->shouldReceive('execute')->andReturn([]);

        $this->runJob($execution, $gateway, $store, $retrieve, $resolver);
    }

    public function test_stores_raw_memory_when_provider_resolution_throws(): void
    {
        $rawOutput = 'Confidential agent output.';
        $execution = $this->makeExecution('completed', ['result' => $rawOutput]);

        $resolver = Mockery::mock(ProviderResolver::class);
        $resolver->shouldReceive('resolve')
            ->andThrow(new DataClassificationException($this->agent->id, 'confidential'));

        $gateway = Mockery::mock(AiGatewayInterface::class);
        $gateway->shouldNotReceive('complete');

        $store = Mockery::mock(StoreMemoryAction::class);
        $store->shouldReceive('execute')
            ->once()
            ->withArgs(function ($teamId, $agentId, $content, $sourceType, $projectId, $sourceId, $metadata) use ($rawOutput) {
                return str_contains($content, $rawOutput)
                    && ($metadata['compressed'] ?? null) === false;
            })
            ->andReturn([]);

        $retrieve = Mockery::mock(RetrieveRelevantMemoriesAction::class);
        $retrieve->shouldReceive('execute')->andReturn([]);

        $this->runJob($execution, $gateway, $store, $retrieve, $resolver);
    }

    public function test_cloud_agent_summarises_with_its_own_provider_and_agent_id(): void
    {
        $execution = $this->makeExecution('completed', ['result' => 'Cloud agent output.']);
        $agentId = $this->agent->id;

        $resolver = Mockery::mock(ProviderResolver::class);
        $resolver->shouldReceive('resolve')
            ->once()
            ->withArgs(function (...$args) use ($agentId) {
                $agent = $args['agent'] ?? ($args[1] ?? null);

                return $agent instanceof Agent && $agent->id === $agentId;
            })
            ->andReturn(['provider' => 'anthropic', 'model' => 'claude-sonnet-4-5-20250929']);

        $gateway = Mockery::mock(AiGatewayInterface::class);
        $gateway->shouldReceive('complete')
            ->once()
            ->withArgs(function (AiRequestDTO $request) use ($agentId) {
                return $request->agentId === $agentId
                    && $request->provider === 'anthropic'
                    && $request->model === 'claude-sonnet-4-5-20250929';
            })
            ->andReturn(new AiResponseDTO(
                content: 'Summary.',
                parsedOutput: null,
                usage: new AiUsageDTO(10, 20, 1),
                provider: 'anthropic',
                model: 'claude-sonnet-4-5-20250929',
                latencyMs: 100,
            ));

        $store = Mockery::mock(StoreMemoryAction::class);
        $store->shouldReceive('execute')
            ->once()
            ->withArgs(function ($teamId, $agentId, $content, $sourceType, $projectId, $sourceId, $metadata) {
                return $content === 'Summary.' && ($metadata['compressed'] ?? null) === true;
            })
            ->andReturn([]);

        $retrieve = Mockery::mock(RetrieveRelevantMemoriesAction::class);
        $retrieve->shouldReceive('execute')->andReturn([]);

        $this->runJob($execution, $gateway, $store, $retrieve, $resolver);
    }

    private function makeExecution(string $status, mixed $output): AgentExecution
    {
        return AgentExecution::create([
            'agent_id' => $this->agent->id,
            'team_id' => $this->team->id,
            'status' => $status,
            'input' => ['task' => 'test'],
            'output' => $output,
            'cost_credits' => 10,
            'duration_ms' => 500,
        ]);
    }

    private function makeJob(AgentExecution $execution): CompressAndStoreExecutionMemoryJob
    {
        return new CompressAndStoreExecutionMemoryJob($execution->id);
    }

    /**
     * Runs the job with (possibly mocked) dependencies.
     */
    private function runJob(AgentExecution $execution, object $gateway, object $store, ?object $retrieve = null, ?object $resolver = null): void
    {
        $retrieve ??= app(RetrieveRelevantMemoriesAction::class);
        $resolver ??= app(ProviderResolver::class);

        /**
         * @var AiGatewayInterface $gateway
         * @var StoreMemoryAction $store
         * @var RetrieveRelevantMemoriesAction $retrieve
         * @var ProviderResolver $resolver
         */
        $this->makeJob($execution)->handle($gateway, $store, $retrieve, $resolver);
    }

    public function test_skips_non_completed_execution(): void
    {
        $execution = $this->makeExecution('failed', ['result' => 'something']);

        $gateway = Mockery::mock(AiGatewayInterface::class);
        $gateway->shouldNotReceive('complete');

        $store = Mockery::mock(StoreMemoryAction::class);
        $store->shouldNotReceive('execute');

        $this->runJob($execution, $gateway, $store);
    }

    public function test_skips_execution_with_empty_output(): void
    {
        $execution = $this->makeExecution('completed', null);

        $gateway = Mockery::mock(AiGatewayInterface::class);
        $gateway->shouldNotReceive('complete');

        $store = Mockery::mock(StoreMemoryAction::class);
        $store->shouldNotReceive('execute');

        $this->runJob($execution, $gateway, $store);
    }

    public function test_stores_compressed_memory_on_successful_completion(): void
    {
        $execution = $this->makeExecution('completed', ['result' => 'Task completed. Found 3 issues.']);

        $compressed = 'Agent found 3 critical issues and completed the task successfully.';

        $gateway = Mockery::mock(AiGatewayInterface::class);
        $gateway->shouldReceive('complete')->once()->andReturn(
            new AiResponseDTO(
                content: $compressed,
                parsedOutput: null,
                usage: new AiUsageDTO(10, 20, 1),
                provider: 'anthropic',
                model: 'claude-haiku-4-5',
                latencyMs: 200,
            ),
        );

        $store = Mockery::mock(StoreMemoryAction::class);
        $store->shouldReceive('execute')
            ->once()
            ->withArgs(function ($teamId, $agentId, $content, $sourceType, $projectId, $sourceId, $metadata) use ($compressed) {
                return $content === $compressed
                    && $sourceType === 'execution'
                    && ($metadata['auto_captured'] ?? false) === true
                    && ($metadata['compressed'] ?? false) === true;
            })
            ->andReturn([]);

        $retrieve = Mockery::mock(RetrieveRelevantMemoriesAction::class);
        $retrieve->shouldReceive('execute')->once()->andReturn([]);

        $this->runJob($execution, $gateway, $store, $retrieve);
    }

    public function test_falls_back_to_raw_output_when_compression_fails(): void
    {
        $rawOutput = 'Raw execution output text.';
        $execution = $this->makeExecution('completed', ['result' => $rawOutput]);

        $gateway = Mockery::mock(AiGatewayInterface::class);
        $gateway->shouldReceive('complete')->once()->andThrow(new \RuntimeException('Gateway unavailable'));

        $capturedContent = null;
        $store = Mockery::mock(StoreMemoryAction::class);
        $store->shouldReceive('execute')
            ->once()
            ->withArgs(function ($teamId, $agentId, $content) use (&$capturedContent) {
                $capturedContent = $content;

                return true;
            })
            ->andReturn([]);

        $retrieve = Mockery::mock(RetrieveRelevantMemoriesAction::class);
        $retrieve->shouldReceive('execute')->once()->andReturn([]);

        $this->runJob($execution, $gateway, $store, $retrieve);

        $this->assertNotNull($capturedContent);
        $this->assertStringContainsString($rawOutput, $capturedContent);
    }
}

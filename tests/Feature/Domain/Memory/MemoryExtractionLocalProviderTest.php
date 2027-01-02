<?php

namespace Tests\Feature\Domain\Memory;

use App\Domain\Agent\Models\Agent;
use App\Domain\Agent\Models\AgentExecution;
use App\Domain\Experiment\Models\Experiment;
use App\Domain\Memory\Actions\ExtractAndStoreMemoriesAction;
use App\Domain\Memory\Actions\ExtractFailureLessonAction;
use App\Domain\Memory\Actions\ExtractSuccessPatternAction;
use App\Domain\Memory\Actions\StoreMemoryAction;
use App\Domain\Shared\Models\Team;
use App\Infrastructure\AI\Contracts\AiGatewayInterface;
use App\Infrastructure\AI\DTOs\AiRequestDTO;
use App\Infrastructure\AI\DTOs\AiResponseDTO;
use App\Infrastructure\AI\DTOs\AiUsageDTO;
use App\Infrastructure\AI\Services\ProviderResolver;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Mockery;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Agents on a local CLI, bridge or self-hosted provider must not trigger a paid
 * memory-extraction call.
 */
class MemoryExtractionLocalProviderTest extends TestCase
{
    use RefreshDatabase;

    private const ACTIONS = [
        'facts' => ExtractAndStoreMemoriesAction::class,
        'failure' => ExtractFailureLessonAction::class,
        'success' => ExtractSuccessPatternAction::class,
    ];

    private const UNPAID_PROVIDERS = [
        'claude-code',
        'claude-code-vps',
        'gemini-cli',
        'bridge_agent',
        'bridge_llm',
        'ollama',
    ];

    private Team $team;

    /** @var list<AiRequestDTO> */
    private array $requests = [];

    private int $stores = 0;

    protected function setUp(): void
    {
        parent::setUp();

        config(['services.platform_api_keys.anthropic' => 'test-key']);

        $this->team = Team::factory()->create();

        $gateway = Mockery::mock(AiGatewayInterface::class);
        $gateway->shouldReceive('complete')->andReturnUsing(function (AiRequestDTO $request): AiResponseDTO {
            $this->requests[] = $request;

            return new AiResponseDTO(
                content: (string) json_encode([
                    'facts' => [['fact' => 'A durable fact', 'confidence' => 0.9]],
                    'lesson' => 'A lesson',
                    'pattern' => 'A pattern',
                    'confidence' => 0.9,
                ]),
                parsedOutput: null,
                usage: new AiUsageDTO(10, 20, 1),
                provider: $request->provider,
                model: $request->model,
                latencyMs: 10,
            );
        });
        $this->app->instance(AiGatewayInterface::class, $gateway);

        $store = Mockery::mock(StoreMemoryAction::class);
        $store->shouldReceive('execute')->andReturnUsing(function (): array {
            $this->stores++;

            return [];
        });
        $this->app->instance(StoreMemoryAction::class, $store);
    }

    /** @return iterable<string, array{string, string}> */
    public static function unpaidProviderCases(): iterable
    {
        foreach (array_keys(self::ACTIONS) as $action) {
            foreach (self::UNPAID_PROVIDERS as $provider) {
                yield "{$action} {$provider}" => [$action, $provider];
            }
        }
    }

    /** @return iterable<string, array{string}> */
    public static function actionCases(): iterable
    {
        foreach (array_keys(self::ACTIONS) as $action) {
            yield $action => [$action];
        }
    }

    #[DataProvider('unpaidProviderCases')]
    public function test_unpaid_agent_makes_no_paid_extraction_call(string $action, string $provider): void
    {
        $this->extract($action, $this->makeAgent($provider, 'some-model'));

        $this->assertCount(0, $this->requests);
        $this->assertSame(0, $this->stores);
    }

    #[DataProvider('actionCases')]
    public function test_agent_inheriting_a_local_team_default_makes_no_call(string $action): void
    {
        $this->team->update(['settings' => [
            'default_llm_provider' => 'claude-code',
            'default_llm_model' => 'sonnet',
        ]]);

        // provider/model columns are NOT NULL; empty strings mean "not set".
        $this->extract($action, $this->makeAgent('', ''));

        $this->assertCount(0, $this->requests);
        $this->assertSame(0, $this->stores);
    }

    #[DataProvider('actionCases')]
    public function test_cloud_agent_resolved_to_local_makes_no_call(string $action): void
    {
        $resolver = Mockery::mock(ProviderResolver::class);
        $resolver->shouldReceive('resolveWithSource')
            ->andReturn(['provider' => 'anthropic', 'model' => 'claude-sonnet-4-5', 'source' => 'agent']);
        $resolver->shouldReceive('resolve')
            ->andReturn(['provider' => 'claude-code', 'model' => 'sonnet']);
        $this->app->instance(ProviderResolver::class, $resolver);

        $this->extract($action, $this->makeAgent('anthropic', 'claude-sonnet-4-5'));

        $this->assertCount(0, $this->requests);
        $this->assertSame(0, $this->stores);
    }

    public function test_lesson_for_an_agent_outside_the_team_makes_no_paid_call(): void
    {
        $agent = Agent::factory()->create([
            'team_id' => Team::factory()->create()->id,
            'provider' => 'claude-code',
            'model' => 'sonnet',
        ]);

        $this->extract('failure', $agent);
        $this->extract('success', $agent);

        $this->assertCount(0, $this->requests);
        $this->assertSame(0, $this->stores);
    }

    #[DataProvider('actionCases')]
    public function test_unpaid_extraction_model_still_runs_for_a_local_agent(string $action): void
    {
        config(['memory.extraction.model' => 'ollama/llama3']);

        $this->extract($action, $this->makeAgent('claude-code', 'sonnet'));

        $this->assertCount(1, $this->requests);
        $this->assertSame('ollama', $this->requests[0]->provider);
        $this->assertSame('llama3', $this->requests[0]->model);
    }

    #[DataProvider('actionCases')]
    public function test_cloud_agent_keeps_paid_extraction(string $action): void
    {
        $this->extract($action, $this->makeAgent('anthropic', 'claude-sonnet-4-5'));

        $this->assertCount(1, $this->requests);
        $this->assertSame('anthropic', $this->requests[0]->provider);
        $this->assertSame('claude-haiku-4-5', $this->requests[0]->model);
        $this->assertSame(1, $this->stores);
    }

    private function makeAgent(string $provider, string $model): Agent
    {
        return Agent::factory()->create([
            'team_id' => $this->team->id,
            'provider' => $provider,
            'model' => $model,
        ]);
    }

    private function extract(string $action, Agent $agent): void
    {
        if ($action === 'facts') {
            $execution = AgentExecution::create([
                'agent_id' => $agent->id,
                'team_id' => $this->team->id,
                'status' => 'completed',
                'input' => ['task' => 'test'],
                'output' => ['result' => 'done'],
                'cost_credits' => 10,
                'duration_ms' => 500,
            ]);

            // Creating the execution stores raw memory through a listener; count extraction only.
            $this->stores = 0;

            app(ExtractAndStoreMemoriesAction::class)->execute($agent->id, $this->team->id, $execution->id);

            return;
        }

        $experiment = Experiment::factory()->create([
            'team_id' => $this->team->id,
            'agent_id' => $agent->id,
        ]);

        app(self::ACTIONS[$action])->execute($experiment->id, $this->team->id);
    }
}

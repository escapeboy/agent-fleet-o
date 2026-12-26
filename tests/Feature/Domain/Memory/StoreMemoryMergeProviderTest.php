<?php

namespace Tests\Feature\Domain\Memory;

use App\Domain\Agent\Models\Agent;
use App\Domain\Memory\Actions\StoreMemoryAction;
use App\Domain\Memory\Models\Memory;
use App\Domain\Shared\Models\Team;
use App\Infrastructure\AI\Contracts\AiGatewayInterface;
use App\Infrastructure\AI\Contracts\EmbeddingProviderInterface;
use App\Infrastructure\AI\DTOs\AiRequestDTO;
use App\Infrastructure\AI\DTOs\AiResponseDTO;
use App\Infrastructure\AI\DTOs\AiUsageDTO;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Mockery;
use Tests\TestCase;

class StoreMemoryMergeProviderTest extends TestCase
{
    use RefreshDatabase;

    private Team $team;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'services.platform_api_keys' => ['anthropic' => 'test-key', 'openai' => 'test-key'],
        ]);

        $this->team = Team::factory()->create();
    }

    private function makeAgent(string $provider, string $model): Agent
    {
        return Agent::factory()->create([
            'team_id' => $this->team->id,
            'provider' => $provider,
            'model' => $model,
        ]);
    }

    public function test_merge_uses_the_resolved_provider_and_model(): void
    {
        $agent = $this->makeAgent('openai', 'gpt-4o');

        $request = null;
        $gateway = Mockery::mock(AiGatewayInterface::class);
        $gateway->shouldReceive('complete')->once()->andReturnUsing(function (AiRequestDTO $dto) use (&$request) {
            $request = $dto;

            return new AiResponseDTO(
                content: 'merged fact',
                parsedOutput: null,
                usage: new AiUsageDTO(promptTokens: 1, completionTokens: 1, costCredits: 0),
                provider: $dto->provider,
                model: $dto->model,
                latencyMs: 1,
            );
        });

        $this->app->instance(AiGatewayInterface::class, $gateway);
        $action = $this->app->make(StoreMemoryAction::class);
        $merged = (new \ReflectionMethod($action, 'mergeContent'))
            ->invoke($action, 'existing', 'new', $this->team->id, $agent->id);

        $this->assertSame('merged fact', $merged);
        $this->assertSame('openai', $request->provider);
        $this->assertSame('gpt-4o-mini', $request->model);
    }

    public function test_local_agent_update_keeps_content_and_only_updates_scores(): void
    {
        $agent = $this->makeAgent('claude-code', 'sonnet');
        $memory = Memory::create([
            'team_id' => $this->team->id,
            'agent_id' => $agent->id,
            'content' => 'existing fact',
            'source_type' => 'execution',
            'confidence' => 0.5,
            'importance' => 0.3,
            'tags' => ['old'],
        ]);

        $gateway = Mockery::mock(AiGatewayInterface::class);
        $gateway->shouldNotReceive('complete');

        $embeddings = Mockery::mock(EmbeddingProviderInterface::class);
        $embeddings->shouldNotReceive('embedForTeam');
        $this->app->instance(EmbeddingProviderInterface::class, $embeddings);

        $this->app->instance(AiGatewayInterface::class, $gateway);
        $action = $this->app->make(StoreMemoryAction::class);
        $result = (new \ReflectionMethod($action, 'handleUpdate'))->invoke(
            $action, $memory, 'new fact', '[0.1]', $this->team->id, $agent->id, 0.9, 0.8, ['new'],
        );

        $this->assertSame('existing fact', $result->content);
        $this->assertEqualsWithDelta(0.9, $result->confidence, 0.001);
        $this->assertEqualsWithDelta(0.8, $result->importance, 0.001);
        $this->assertSame(['old', 'new'], $result->tags);
    }
}

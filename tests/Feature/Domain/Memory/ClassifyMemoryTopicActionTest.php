<?php

namespace Tests\Feature\Domain\Memory;

use App\Domain\Agent\Models\Agent;
use App\Domain\Memory\Actions\ClassifyMemoryTopicAction;
use App\Domain\Memory\Models\Memory;
use App\Domain\Shared\Models\Team;
use App\Infrastructure\AI\Contracts\AiGatewayInterface;
use App\Infrastructure\AI\DTOs\AiRequestDTO;
use App\Infrastructure\AI\DTOs\AiResponseDTO;
use App\Infrastructure\AI\DTOs\AiUsageDTO;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Mockery;
use Tests\TestCase;

class ClassifyMemoryTopicActionTest extends TestCase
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

    private function makeMemory(string $provider, string $model): Memory
    {
        $agent = Agent::factory()->create([
            'team_id' => $this->team->id,
            'provider' => $provider,
            'model' => $model,
        ]);

        return Memory::create([
            'team_id' => $this->team->id,
            'agent_id' => $agent->id,
            'content' => 'The login flow moved to passkeys.',
            'source_type' => 'execution',
        ]);
    }

    public function test_uses_the_resolved_provider_and_saves_the_topic(): void
    {
        $memory = $this->makeMemory('openai', 'gpt-4o');

        $request = null;
        $gateway = Mockery::mock(AiGatewayInterface::class);
        $gateway->shouldReceive('complete')->once()->andReturnUsing(function (AiRequestDTO $dto) use (&$request) {
            $request = $dto;

            return new AiResponseDTO(
                content: "```json\n{\"topic\": \"auth_migration\", \"category\": \"facts\"}\n```",
                parsedOutput: null,
                usage: new AiUsageDTO(promptTokens: 1, completionTokens: 1, costCredits: 0),
                provider: $dto->provider,
                model: $dto->model,
                latencyMs: 1,
            );
        });
        $this->app->instance(AiGatewayInterface::class, $gateway);

        app(ClassifyMemoryTopicAction::class)->execute($memory);

        $this->assertSame('openai', $request->provider);
        $this->assertSame('gpt-4o-mini', $request->model);
        $this->assertSame('auth_migration', $memory->fresh()->topic);
    }

    public function test_local_agent_makes_no_gateway_call_and_leaves_topic_null(): void
    {
        $memory = $this->makeMemory('claude-code', 'sonnet');

        $gateway = Mockery::mock(AiGatewayInterface::class);
        $gateway->shouldNotReceive('complete');
        $this->app->instance(AiGatewayInterface::class, $gateway);

        app(ClassifyMemoryTopicAction::class)->execute($memory);

        $this->assertNull($memory->fresh()->topic);
    }
}

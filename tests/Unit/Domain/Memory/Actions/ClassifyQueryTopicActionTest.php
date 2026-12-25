<?php

namespace Tests\Unit\Domain\Memory\Actions;

use App\Domain\Memory\Actions\ClassifyQueryTopicAction;
use App\Domain\Memory\Services\MemoryHelperModelResolver;
use App\Infrastructure\AI\Contracts\AiGatewayInterface;
use App\Infrastructure\AI\DTOs\AiRequestDTO;
use App\Infrastructure\AI\DTOs\AiResponseDTO;
use App\Infrastructure\AI\DTOs\AiUsageDTO;
use Illuminate\Support\Facades\Cache;
use Mockery;
use Mockery\MockInterface;
use Tests\TestCase;

class ClassifyQueryTopicActionTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
    }

    private function makeResponse(string $content): AiResponseDTO
    {
        return new AiResponseDTO(
            content: $content,
            parsedOutput: null,
            usage: new AiUsageDTO(promptTokens: 10, completionTokens: 5, costCredits: 0),
            provider: 'anthropic',
            model: 'claude-haiku-4-5-20251001',
            latencyMs: 50,
        );
    }

    private function makeAction(MockInterface $gateway, ?MockInterface $models = null): ClassifyQueryTopicAction
    {
        $this->app->instance(AiGatewayInterface::class, $gateway);
        $this->app->instance(
            MemoryHelperModelResolver::class,
            $models ?? $this->makeModels(['provider' => 'openai', 'model' => 'gpt-4o-mini']),
        );

        return $this->app->make(ClassifyQueryTopicAction::class);
    }

    /** @param  array{provider: string, model: string}|null  $resolved */
    private function makeModels(?array $resolved): MockInterface
    {
        $models = Mockery::mock(MemoryHelperModelResolver::class);
        $models->shouldReceive('resolve')->andReturn($resolved);

        return $models;
    }

    public function test_uses_the_resolved_provider_and_model(): void
    {
        $request = null;
        $gateway = Mockery::mock(AiGatewayInterface::class);
        $gateway->shouldReceive('complete')->once()->andReturnUsing(function (AiRequestDTO $dto) use (&$request) {
            $request = $dto;

            return $this->makeResponse('{"topic": "login"}');
        });

        $this->makeAction($gateway)->execute('How does login work?', 'team-1');

        $this->assertSame('openai', $request->provider);
        $this->assertSame('gpt-4o-mini', $request->model);
    }

    public function test_null_resolution_returns_null_without_a_gateway_call(): void
    {
        $gateway = Mockery::mock(AiGatewayInterface::class);
        $gateway->shouldNotReceive('complete');

        $this->assertNull($this->makeAction($gateway, $this->makeModels(null))->execute('some query', 'team-1'));
    }

    public function test_agent_id_is_passed_to_the_resolver(): void
    {
        $gateway = Mockery::mock(AiGatewayInterface::class);
        $gateway->shouldNotReceive('complete');

        $models = Mockery::mock(MemoryHelperModelResolver::class);
        $models->shouldReceive('resolve')->once()->with('team-1', 'agent-1')->andReturn(null);

        $this->assertNull($this->makeAction($gateway, $models)->execute('some query', 'team-1', 'agent-1'));
    }

    public function test_cached_topic_is_not_shared_between_teams_or_providers(): void
    {
        $gateway = Mockery::mock(AiGatewayInterface::class);
        $gateway->shouldReceive('complete')
            ->times(3)
            ->andReturn($this->makeResponse('{"topic": "checkout_flow"}'));

        $openai = $this->makeAction($gateway);
        $google = $this->makeAction($gateway, $this->makeModels(['provider' => 'google', 'model' => 'gemini-2.5-flash']));

        $openai->execute('How do I pay?', 'team-1');
        $openai->execute('How do I pay?', 'team-2');
        $google->execute('How do I pay?', 'team-1');
    }

    public function test_returns_null_for_empty_query(): void
    {
        $gateway = Mockery::mock(AiGatewayInterface::class);
        $gateway->shouldNotReceive('complete');

        $action = $this->makeAction($gateway);

        $this->assertNull($action->execute(''));
        $this->assertNull($action->execute('   '));
    }

    public function test_returns_normalised_snake_case_slug_on_success(): void
    {
        $gateway = Mockery::mock(AiGatewayInterface::class);
        $gateway->shouldReceive('complete')
            ->once()
            ->andReturn($this->makeResponse('{"topic": "Auth Migration"}'));

        $action = $this->makeAction($gateway);
        $result = $action->execute('How does login work?');

        $this->assertSame('auth_migration', $result);
    }

    public function test_reads_json_wrapped_in_a_markdown_fence(): void
    {
        $gateway = Mockery::mock(AiGatewayInterface::class);
        $gateway->shouldReceive('complete')
            ->once()
            ->andReturn($this->makeResponse("```json\n{\"topic\": \"auth_migration\"}\n```"));

        $this->assertSame('auth_migration', $this->makeAction($gateway)->execute('How does login work?'));
    }

    public function test_returns_null_when_gateway_throws(): void
    {
        $gateway = Mockery::mock(AiGatewayInterface::class);
        $gateway->shouldReceive('complete')
            ->once()
            ->andThrow(new \RuntimeException('API down'));

        $action = $this->makeAction($gateway);
        $result = $action->execute('some query');

        $this->assertNull($result);
    }

    public function test_returns_null_when_response_is_not_json(): void
    {
        $gateway = Mockery::mock(AiGatewayInterface::class);
        $gateway->shouldReceive('complete')
            ->once()
            ->andReturn($this->makeResponse('not json'));

        $action = $this->makeAction($gateway);
        $result = $action->execute('some query');

        $this->assertNull($result);
    }

    public function test_returns_null_when_topic_field_is_null(): void
    {
        $gateway = Mockery::mock(AiGatewayInterface::class);
        $gateway->shouldReceive('complete')
            ->once()
            ->andReturn($this->makeResponse('{"topic": null}'));

        $action = $this->makeAction($gateway);
        $result = $action->execute('vague question?');

        $this->assertNull($result);
    }

    public function test_caches_result_and_calls_gateway_only_once_for_same_query(): void
    {
        $gateway = Mockery::mock(AiGatewayInterface::class);
        $gateway->shouldReceive('complete')
            ->once()
            ->andReturn($this->makeResponse('{"topic": "checkout_flow"}'));

        $action = $this->makeAction($gateway);

        $first = $action->execute('How do I pay?');
        $second = $action->execute('How do I pay?');

        $this->assertSame('checkout_flow', $first);
        $this->assertSame('checkout_flow', $second);
    }

    public function test_cache_key_is_case_insensitive(): void
    {
        $gateway = Mockery::mock(AiGatewayInterface::class);
        $gateway->shouldReceive('complete')
            ->once()
            ->andReturn($this->makeResponse('{"topic": "login_flow"}'));

        $action = $this->makeAction($gateway);

        $lower = $action->execute('login');
        $upper = $action->execute('Login');

        $this->assertSame('login_flow', $lower);
        $this->assertSame('login_flow', $upper);
    }

    public function test_slug_is_capped_at_50_chars(): void
    {
        $longSlug = str_repeat('a', 60);

        $gateway = Mockery::mock(AiGatewayInterface::class);
        $gateway->shouldReceive('complete')
            ->once()
            ->andReturn($this->makeResponse('{"topic": "'.$longSlug.'"}'));

        $action = $this->makeAction($gateway);
        $result = $action->execute('some query about a very long topic');

        $this->assertNotNull($result);
        $this->assertLessThanOrEqual(50, mb_strlen($result));
    }
}

<?php

namespace Tests\Feature\Infrastructure\AI;

use App\Domain\Shared\Models\Team;
use App\Infrastructure\AI\DTOs\AiRequestDTO;
use App\Infrastructure\AI\DTOs\AiResponseDTO;
use App\Infrastructure\AI\DTOs\AiUsageDTO;
use App\Infrastructure\AI\Exceptions\PaidProviderBlockedException;
use App\Infrastructure\AI\Gateways\FallbackAiGateway;
use App\Infrastructure\AI\Gateways\LocalBridgeGateway;
use App\Infrastructure\AI\Gateways\PrismAiGateway;
use App\Infrastructure\AI\Services\CircuitBreaker;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use RuntimeException;
use Tests\TestCase;

class SubscriptionOnlyGatewayTest extends TestCase
{
    use RefreshDatabase;

    private PrismAiGateway&MockObject $prism;

    private LocalBridgeGateway&MockObject $bridge;

    private FallbackAiGateway $gateway;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'services.anthropic.key' => 'sk-test',
            'services.openai.key' => 'sk-test',
            'ai.providers.ollama.key' => 'unused',
            'ai_routing.provider_ranking.default_sort' => null,
            'ai_routing.shadow_traffic.enabled' => false,
        ]);

        $this->prism = $this->createMock(PrismAiGateway::class);
        $this->bridge = $this->createMock(LocalBridgeGateway::class);
        $circuitBreaker = $this->createMock(CircuitBreaker::class);
        $circuitBreaker->method('isAvailable')->willReturn(true);

        $this->gateway = new FallbackAiGateway($this->prism, $circuitBreaker, [], null, $this->bridge);
    }

    /** @return array<string, array{string}> */
    public static function methods(): array
    {
        return ['complete' => ['complete'], 'stream' => ['stream']];
    }

    #[DataProvider('methods')]
    public function test_failing_bridge_request_never_falls_back_to_a_paid_provider(string $method): void
    {
        $error = new RuntimeException('bridge offline');
        $this->bridge->expects($this->once())->method($method)->willThrowException($error);
        $this->prism->expects($this->never())->method($method);

        $request = $this->request('bridge_agent', 'claude-code', $this->team(true), [
            ['provider' => 'anthropic', 'model' => 'claude-sonnet-5-5'],
        ]);

        try {
            $this->gateway->{$method}($request);
            $this->fail('Expected the bridge error.');
        } catch (RuntimeException $e) {
            $this->assertSame($error, $e);
        }
    }

    #[DataProvider('methods')]
    public function test_paid_providers_without_an_allowed_fallback_throw_a_clear_error(string $method): void
    {
        $this->prism->expects($this->never())->method($method);

        $request = $this->request('anthropic', 'claude-sonnet-5-5', $this->team(true), [
            ['provider' => 'openai', 'model' => 'gpt-4o'],
        ]);

        try {
            $this->gateway->{$method}($request);
            $this->fail('Expected PaidProviderBlockedException.');
        } catch (PaidProviderBlockedException $e) {
            $this->assertSame(['anthropic', 'openai'], $e->providers);
            $this->assertStringContainsString('anthropic, openai', $e->getMessage());
            $this->assertStringContainsString('Team Settings', $e->getMessage());
        }
    }

    #[DataProvider('methods')]
    public function test_paid_primary_moves_to_an_allowed_fallback(string $method): void
    {
        $this->prism->expects($this->never())->method($method);
        $this->bridge->expects($this->once())->method($method)->willReturn($this->response('bridge_agent'));

        $response = $this->gateway->{$method}($this->request('anthropic', 'claude-sonnet-5-5', $this->team(true), [
            ['provider' => 'bridge_agent', 'model' => 'claude-code'],
        ]));

        $this->assertSame('bridge_agent', $response->provider);
    }

    #[DataProvider('methods')]
    public function test_self_hosted_provider_stays_allowed_and_keeps_its_own_error(string $method): void
    {
        $error = new RuntimeException('ollama down');
        $this->prism->expects($this->once())->method($method)->willThrowException($error);

        $request = $this->request('ollama', 'llama3', $this->team(true), [
            ['provider' => 'openai', 'model' => 'gpt-4o'],
        ]);

        try {
            $this->gateway->{$method}($request);
            $this->fail('Expected the ollama error.');
        } catch (RuntimeException $e) {
            $this->assertSame($error, $e);
        }
    }

    #[DataProvider('methods')]
    public function test_setting_off_keeps_the_paid_fallback(string $method): void
    {
        $this->bridge->method($method)->willThrowException(new RuntimeException('bridge offline'));
        $this->prism->expects($this->once())->method($method)->willReturn($this->response('anthropic'));

        $response = $this->gateway->{$method}($this->request('bridge_agent', 'claude-code', $this->team(false), [
            ['provider' => 'anthropic', 'model' => 'claude-sonnet-5-5'],
        ]));

        $this->assertSame('anthropic', $response->provider);
    }

    public function test_request_without_a_team_is_not_restricted(): void
    {
        $this->prism->expects($this->once())->method('complete')->willReturn($this->response('anthropic'));

        $response = $this->gateway->complete($this->request('anthropic', 'claude-sonnet-5-5', null));

        $this->assertSame('anthropic', $response->provider);
    }

    private function team(bool $subscriptionOnly): string
    {
        return Team::create([
            'name' => 'Subscription Team',
            'slug' => 'subscription-team-'.uniqid(),
            'owner_id' => User::factory()->create()->id,
            'settings' => $subscriptionOnly ? ['features' => ['subscription_only_ai' => true]] : [],
        ])->id;
    }

    /** @param  list<array{provider: string, model: string}>|null  $chain */
    private function request(string $provider, string $model, ?string $teamId, ?array $chain = null): AiRequestDTO
    {
        return new AiRequestDTO(
            provider: $provider,
            model: $model,
            systemPrompt: 'test',
            userPrompt: 'test',
            teamId: $teamId,
            fallbackChain: $chain,
        );
    }

    private function response(string $provider): AiResponseDTO
    {
        return new AiResponseDTO(
            content: 'ok',
            parsedOutput: null,
            usage: new AiUsageDTO(promptTokens: 1, completionTokens: 1, costCredits: 0),
            provider: $provider,
            model: 'model',
            latencyMs: 1,
        );
    }
}

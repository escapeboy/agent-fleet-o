<?php

namespace Tests\Feature\Infrastructure\AI;

use App\Domain\Budget\Services\CostCalculator;
use App\Domain\Shared\Models\Team;
use App\Infrastructure\AI\DTOs\AiRequestDTO;
use App\Infrastructure\AI\DTOs\AiResponseDTO;
use App\Infrastructure\AI\DTOs\AiUsageDTO;
use App\Infrastructure\AI\Enums\BudgetPressureLevel;
use App\Infrastructure\AI\Enums\RequestComplexity;
use App\Infrastructure\AI\Middleware\BudgetPressureRouting;
use App\Infrastructure\AI\Services\ComplexityClassifier;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class SubscriptionOnlyBudgetPressureTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config(['experiments.model_tiers.cheap' => ['anthropic' => 'claude-haiku-4-5']]);
    }

    public function test_setting_on_keeps_a_self_hosted_request_under_budget_pressure(): void
    {
        $passed = $this->route('ollama', 'llama3', true);

        $this->assertSame('ollama', $passed->provider);
        $this->assertSame('llama3', $passed->model);
    }

    public function test_setting_off_still_reroutes_to_the_cheap_tier(): void
    {
        $passed = $this->route('ollama', 'llama3', false);

        $this->assertSame('anthropic', $passed->provider);
        $this->assertSame('claude-haiku-4-5', $passed->model);
    }

    public function test_setting_on_still_downgrades_within_a_paid_provider(): void
    {
        $passed = $this->route('anthropic', 'claude-opus-5-5', true);

        $this->assertSame('claude-haiku-4-5', $passed->model);
    }

    private function route(string $provider, string $model, bool $subscriptionOnly): AiRequestDTO
    {
        $team = Team::create([
            'name' => 'Pressure Team',
            'slug' => 'pressure-team-'.uniqid(),
            'owner_id' => User::factory()->create()->id,
            'settings' => $subscriptionOnly ? ['features' => ['subscription_only_ai' => true]] : [],
        ]);

        $classifier = $this->createStub(ComplexityClassifier::class);
        $classifier->method('classify')->willReturn(RequestComplexity::Standard);

        $costCalculator = $this->createStub(CostCalculator::class);
        $costCalculator->method('getBudgetPressureLevel')->willReturn(BudgetPressureLevel::High);

        $captured = null;

        (new BudgetPressureRouting($classifier, $costCalculator))->handle(
            new AiRequestDTO(
                provider: $provider,
                model: $model,
                systemPrompt: 'BASE PROMPT',
                userPrompt: 'do the thing',
                teamId: $team->id,
            ),
            function (AiRequestDTO $passed) use (&$captured) {
                $captured = $passed;

                return new AiResponseDTO(
                    content: 'ok',
                    parsedOutput: null,
                    usage: new AiUsageDTO(promptTokens: 1, completionTokens: 1, costCredits: 0),
                    provider: $passed->provider,
                    model: $passed->model,
                    latencyMs: 1,
                );
            },
        );

        $this->assertInstanceOf(AiRequestDTO::class, $captured);

        return $captured;
    }
}

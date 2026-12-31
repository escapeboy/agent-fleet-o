<?php

namespace Tests\Unit\Infrastructure\AI;

use App\Domain\Budget\Services\CostCalculator;
use App\Infrastructure\AI\DTOs\AiRequestDTO;
use App\Infrastructure\AI\DTOs\AiResponseDTO;
use App\Infrastructure\AI\Gateways\PrismAiGateway;
use Illuminate\Support\Facades\Http;
use Prism\Prism\Tool;
use Tests\TestCase;

class PrismAiGatewayToolLoopGuardTest extends TestCase
{
    private int $runs = 0;

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'prism.providers.anthropic.api_key' => 'test-key',
            'agent.tool_loop.semantic_critical_threshold' => 3,
            'agent.tool_loop.repeated_error_threshold' => 5,
        ]);
    }

    /** @return array<string, mixed> */
    private function message(array $content, string $stopReason): array
    {
        return [
            'id' => 'msg_1', 'type' => 'message', 'role' => 'assistant', 'model' => 'claude-sonnet-4-5',
            'content' => $content,
            'stop_reason' => $stopReason,
            'usage' => ['input_tokens' => 10, 'output_tokens' => 5],
        ];
    }

    /** @return array<string, mixed> */
    private function toolUse(string $id): array
    {
        return ['type' => 'tool_use', 'id' => $id, 'name' => 'search', 'input' => ['q' => 'x']];
    }

    /** @param  list<array<string, mixed>>  $messages */
    private function fakeMessages(array $messages): void
    {
        $sequence = Http::sequence();
        foreach ($messages as $message) {
            $sequence->push($message);
        }
        Http::fake(['api.anthropic.com/*' => $sequence]);
    }

    private function execute(?string $agentId): AiResponseDTO
    {
        $tool = (new Tool)
            ->as('search')
            ->for('Search')
            ->withStringParameter('q', 'query')
            ->using(function (string $q): string {
                $this->runs++;

                return 'nothing found';
            });

        $request = new AiRequestDTO(
            provider: 'anthropic',
            model: 'claude-sonnet-4-5',
            systemPrompt: 'sys',
            userPrompt: 'hi',
            agentId: $agentId,
            tools: [$tool],
            maxSteps: 10,
        );

        $method = (new \ReflectionClass(PrismAiGateway::class))->getMethod('executeRequest');

        return $method->invoke(new PrismAiGateway(new CostCalculator), $request);
    }

    private function fakeLoop(): void
    {
        $messages = [];
        for ($i = 1; $i <= 5; $i++) {
            $messages[] = $this->message([$this->toolUse("toolu_{$i}")], 'tool_use');
        }
        $messages[] = $this->message([['type' => 'text', 'text' => 'stopped']], 'end_turn');
        $this->fakeMessages($messages);
    }

    public function test_tool_stops_running_at_the_threshold(): void
    {
        $this->fakeLoop();

        $response = $this->execute('agent-1');

        $this->assertSame(3, $this->runs);
        $this->assertSame('stopped', $response->content);
        $this->assertSame('repeated_call', $response->loopAnalysis['tripped']['kind'] ?? null);
        $this->assertSame('search', $response->loopAnalysis['tripped']['tool'] ?? null);
        $this->assertSame(3, $response->loopAnalysis['tripped']['repeats'] ?? null);
        $this->assertSame(60, $response->usage->promptTokens);
    }

    public function test_trip_is_reported_for_a_run_of_two_steps(): void
    {
        config(['agent.tool_loop.semantic_critical_threshold' => 2]);
        $this->fakeMessages([
            $this->message([$this->toolUse('toolu_1'), $this->toolUse('toolu_2')], 'tool_use'),
            $this->message([['type' => 'text', 'text' => 'stopped']], 'end_turn'),
        ]);

        $response = $this->execute('agent-1');

        $this->assertSame(0, $response->loopAnalysis['max_repeat'] ?? null);
        $this->assertSame([], $response->loopAnalysis['distribution'] ?? null);
        $this->assertSame(2, $response->loopAnalysis['tripped']['repeats'] ?? null);
        $this->assertSame(20, $response->usage->promptTokens);
    }

    public function test_requests_without_an_agent_are_not_guarded(): void
    {
        $this->fakeLoop();

        $response = $this->execute(null);

        $this->assertSame(5, $this->runs);
        $this->assertArrayNotHasKey('tripped', $response->loopAnalysis ?? []);
    }
}

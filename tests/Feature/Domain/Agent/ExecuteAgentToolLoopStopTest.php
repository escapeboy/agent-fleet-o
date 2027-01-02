<?php

namespace Tests\Feature\Domain\Agent;

use App\Domain\Agent\Actions\ExecuteAgentAction;
use App\Domain\Agent\Models\Agent;
use App\Domain\Agent\Models\AgentRuntimeState;
use App\Domain\Agent\Services\ToolRecoveryOrchestrator;
use App\Domain\Shared\Models\Team;
use App\Infrastructure\AI\DTOs\AiResponseDTO;
use App\Infrastructure\AI\DTOs\AiUsageDTO;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Mockery;
use ReflectionClass;
use Tests\TestCase;

class ExecuteAgentToolLoopStopTest extends TestCase
{
    use RefreshDatabase;

    public function test_tripped_tool_loop_fails_the_execution_with_its_cost(): void
    {
        $user = User::factory()->create();
        $team = Team::create([
            'name' => 'T',
            'slug' => 't-'.uniqid(),
            'owner_id' => $user->id,
            'settings' => [],
        ]);
        $user->update(['current_team_id' => $team->id]);
        $agent = Agent::factory()->create([
            'team_id' => $team->id,
            'provider' => 'anthropic',
            'model' => 'claude-sonnet-4-5',
            'budget_spent_credits' => 0,
        ]);
        AgentRuntimeState::create(['agent_id' => $agent->id, 'team_id' => $team->id]);

        $reason = "Tool 'search' was called 5 times with the same arguments and returned the same result";
        $response = new AiResponseDTO(
            content: 'The run was stopped.',
            parsedOutput: null,
            usage: new AiUsageDTO(promptTokens: 100, completionTokens: 20, costCredits: 7),
            provider: 'anthropic',
            model: 'claude-sonnet-4-5',
            latencyMs: 0,
            toolCallsCount: 6,
            stepsCount: 6,
            loopAnalysis: [
                'max_repeat' => 6,
                'distribution' => [],
                'tripped' => ['kind' => 'repeated_call', 'tool' => 'search', 'repeats' => 5, 'reason' => $reason],
            ],
        );

        $orchestrator = Mockery::mock(ToolRecoveryOrchestrator::class);
        $orchestrator->shouldReceive('attempt')->once()->andReturn([$response, null, false]);
        $this->app->instance(ToolRecoveryOrchestrator::class, $orchestrator);

        $action = app(ExecuteAgentAction::class);
        $method = (new ReflectionClass($action))->getMethod('executeWithTools');
        $result = $method->invoke($action, $agent, ['task' => 'do it'], [], $team->id, $user->id, null);

        $execution = $result['execution'];
        $this->assertNull($result['output']);
        $this->assertSame('failed', $execution->status);
        $this->assertSame($reason, $execution->error_message);
        $this->assertSame(7, (int) $execution->cost_credits);
        $this->assertSame(['result' => 'The run was stopped.'], $execution->output);
        $this->assertSame(7, (int) $agent->fresh()->budget_spent_credits);

        $state = AgentRuntimeState::withoutGlobalScopes()->where('agent_id', $agent->id)->firstOrFail();
        $this->assertSame(1, (int) $state->total_executions);
        $this->assertSame(7, (int) $state->total_cost_credits);
    }
}

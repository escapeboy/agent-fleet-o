<?php

namespace Tests\Feature\Domain\Tool;

use App\Domain\Agent\Models\Agent;
use App\Domain\Agent\Models\AgentToolLockout;
use App\Domain\Shared\Models\Team;
use App\Domain\Tool\Actions\ResolveAgentToolsAction;
use App\Domain\Tool\Models\Tool;
use App\Domain\Tool\Services\SshExecutor;
use App\Domain\Tool\Services\ToolTranslator;
use App\Infrastructure\AI\Contracts\AiGatewayInterface;
use App\Infrastructure\AI\DTOs\AiRequestDTO;
use App\Infrastructure\AI\DTOs\AiResponseDTO;
use App\Infrastructure\AI\DTOs\AiUsageDTO;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Process;
use Mockery;
use Mockery\MockInterface;
use Prism\Prism\Tool as PrismTool;
use ReflectionMethod;
use Tests\TestCase;

/**
 * Proves the ToolTranslator wiring: the governanceDenial() helper that every
 * mutating built-in closure calls returns the agent-facing "Error: blocked by
 * governance" string on deny, and is a no-op without an agent / when disabled.
 */
class ToolTranslatorGovernanceTest extends TestCase
{
    use RefreshDatabase;

    private function denial(?Agent $agent, string $tool, array $args): ?string
    {
        $m = new ReflectionMethod(ToolTranslator::class, 'governanceDenial');
        $m->setAccessible(true);

        return $m->invoke(app(ToolTranslator::class), $agent, $tool, $args);
    }

    public function test_null_agent_is_no_op(): void
    {
        config(['agent.tool_governance.enabled' => true]);
        $this->assertNull($this->denial(null, 'file_write', ['path' => 'x']));
    }

    public function test_disabled_governance_is_no_op(): void
    {
        config(['agent.tool_governance.enabled' => false]);
        $team = Team::factory()->create();
        $agent = Agent::factory()->create(['team_id' => $team->id]);
        AgentToolLockout::factory()->create(['team_id' => $team->id, 'resource' => 'src/auth.php']);

        $this->assertNull($this->denial($agent, 'file_write', ['path' => 'src/auth.php']));
    }

    public function test_blocked_call_returns_governance_error_string(): void
    {
        config(['agent.tool_governance.enabled' => true]);
        $team = Team::factory()->create();
        $agent = Agent::factory()->create(['team_id' => $team->id]);
        AgentToolLockout::factory()->create([
            'team_id' => $team->id,
            'resource' => 'src/auth.php',
            'reason' => 'Locked pending review.',
        ]);

        $denial = $this->denial($agent, 'file_write', ['path' => 'src/auth.php', 'content' => 'x']);

        $this->assertSame('Error: blocked by governance — Locked pending review.', $denial);
    }

    public function test_allowed_call_returns_null(): void
    {
        config(['agent.tool_governance.enabled' => true]);
        $team = Team::factory()->create();
        $agent = Agent::factory()->create(['team_id' => $team->id]);

        $this->assertNull($this->denial($agent, 'file_write', ['path' => 'src/clean.php', 'content' => 'x']));
    }

    /** @var array<int, AiRequestDTO> */
    private array $judged = [];

    private function denyingJudge(): void
    {
        /** @var AiGatewayInterface&MockInterface $gateway */
        $gateway = Mockery::mock(AiGatewayInterface::class);
        $gateway->shouldReceive('complete')->andReturnUsing(function (AiRequestDTO $request): AiResponseDTO {
            $this->judged[] = $request;

            return new AiResponseDTO(
                content: '{"verdict":"deny","reason":"no"}',
                parsedOutput: null,
                usage: new AiUsageDTO(promptTokens: 1, completionTokens: 1, costCredits: 0),
                provider: $request->provider,
                model: $request->model,
                latencyMs: 0,
            );
        });
        app()->instance(AiGatewayInterface::class, $gateway);
    }

    private function judgedAgent(string $kind, array $transport = []): Agent
    {
        $team = Team::factory()->create();
        $agent = Agent::factory()->create(['team_id' => $team->id, 'config' => ['tool_judge' => 'block']]);
        $tool = Tool::factory()->builtIn()->create([
            'team_id' => $team->id,
            'transport_config' => ['kind' => $kind] + $transport,
        ]);
        $agent->tools()->attach($tool->id, ['priority' => 0]);

        return $agent;
    }

    private function resolvedTool(Agent $agent, string $name, ?string $task = null): PrismTool
    {
        return collect(app(ResolveAgentToolsAction::class)->execute($agent, semanticQuery: $task))
            ->firstOrFail(fn (PrismTool $tool) => $tool->name() === $name);
    }

    public function test_bash_tool_passes_the_task_to_the_judge_and_does_not_run_a_denied_command(): void
    {
        $this->denyingJudge();
        Process::fake();
        $agent = $this->judgedAgent('bash', ['allowed_commands' => ['echo'], 'allowed_paths' => [sys_get_temp_dir()]]);

        $output = $this->resolvedTool($agent, 'bash_execute', 'Summarise the nightly report')->handle(command: 'echo hi');

        $this->assertStringContainsString('Error: blocked by governance', (string) $output);
        $this->assertStringContainsString('Summarise the nightly report', $this->judged[0]->userPrompt);
        Process::assertNothingRan();
    }

    public function test_file_write_reaches_the_judge(): void
    {
        $this->denyingJudge();
        $path = sys_get_temp_dir().'/judge-'.uniqid().'.txt';
        $agent = $this->judgedAgent('filesystem', ['allowed_paths' => [sys_get_temp_dir()]]);

        $output = $this->resolvedTool($agent, 'file_write', 'Write notes')->handle(path: $path, content: 'x');

        $this->assertStringContainsString('Error: blocked by governance', (string) $output);
        $this->assertStringContainsString('Write notes', $this->judged[0]->userPrompt);
        $this->assertFileDoesNotExist($path);
    }

    public function test_ssh_execute_reaches_the_judge(): void
    {
        $this->denyingJudge();
        $this->mock(SshExecutor::class)->shouldNotReceive('execute');
        $agent = $this->judgedAgent('ssh', ['host' => 'host.invalid', 'credential_id' => 'credential-1']);

        $output = $this->resolvedTool($agent, 'ssh_execute', 'Check uptime')->handle(command: 'uptime');

        $this->assertStringContainsString('Error: blocked by governance', (string) $output);
        $this->assertStringContainsString('Check uptime', $this->judged[0]->userPrompt);
    }
}

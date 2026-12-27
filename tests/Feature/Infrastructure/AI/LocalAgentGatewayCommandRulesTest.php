<?php

namespace Tests\Feature\Infrastructure\AI;

use App\Domain\Agent\Models\Agent;
use App\Domain\Approval\Actions\CreatePermissionDenialProposalsAction;
use App\Domain\Approval\Models\ActionProposal;
use App\Domain\Shared\Models\Team;
use App\Infrastructure\AI\DTOs\AiRequestDTO;
use App\Infrastructure\AI\Gateways\ClaudeCodeSettingsBuilder;
use App\Infrastructure\AI\Gateways\LocalAgentGateway;
use App\Infrastructure\AI\Services\LocalAgentDiscovery;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Mockery;
use Mockery\MockInterface;
use RuntimeException;
use Tests\TestCase;

/**
 * A fake claude binary on the direct path runs the PreToolUse hook it finds
 * in --settings, the way the CLI would, for each command of the test.
 */
class LocalAgentGatewayCommandRulesTest extends TestCase
{
    use RefreshDatabase;

    private Team $team;

    private string $dir;

    protected function setUp(): void
    {
        parent::setUp();
        config(['decision_rubric.enabled' => false]);

        $this->team = Team::factory()->create();
        $this->dir = sys_get_temp_dir().'/claude-rules-'.bin2hex(random_bytes(6));
        mkdir($this->dir, 0700, true);

        file_put_contents($this->dir.'/claude', '#!'.PHP_BINARY."\n".<<<'PHP'
<?php
$run = json_decode(file_get_contents(__DIR__.'/run.json'), true);
$settings = json_decode($argv[array_search('--settings', $argv, true) + 1], true);
$hook = $settings['hooks']['PreToolUse'][0]['hooks'][0]['command'] ?? null;
$codes = [];
foreach ($hook === null ? [] : $run['commands'] as $command) {
    $process = proc_open(['sh', '-c', $hook], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    fwrite($pipes[0], json_encode(['tool_name' => 'Bash', 'tool_input' => ['command' => $command]]));
    fclose($pipes[0]);
    stream_get_contents($pipes[1]);
    stream_get_contents($pipes[2]);
    $codes[] = proc_close($process);
}
file_put_contents(__DIR__.'/seen.json', json_encode(['settings' => $settings, 'codes' => $codes]));
if ($run['fail']) {
    exit(2);
}
echo json_encode(['type' => 'result', 'result' => 'done', 'permission_denials' => $run['denials']]);
PHP);
        chmod($this->dir.'/claude', 0755);

        config([
            'local_agents.timeout' => 60,
            'local_agents.working_directory' => $this->dir,
        ]);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->dir.'/*') ?: [] as $file) {
            @unlink($file);
        }
        @rmdir($this->dir);
        Mockery::close();
        parent::tearDown();
    }

    /**
     * @param  list<string>  $commands
     * @param  list<array<string, mixed>>  $denials
     * @return array{settings: array<string, mixed>, codes: list<int>}
     */
    private function runAgent(?Agent $agent, array $commands, array $denials = [], bool $fail = false): array
    {
        file_put_contents($this->dir.'/run.json', json_encode(compact('commands', 'denials', 'fail')));

        /** @var LocalAgentDiscovery&MockInterface $discovery */
        $discovery = Mockery::mock(LocalAgentDiscovery::class);
        $discovery->shouldReceive('agentConfig')->andReturn(['name' => 'Claude Code', 'binary' => 'claude']);
        $discovery->shouldReceive('isBridgeMode')->andReturn(false);
        $discovery->shouldReceive('binaryPath')->andReturn($this->dir.'/claude');

        try {
            (new LocalAgentGateway($discovery))->complete(new AiRequestDTO(
                provider: 'claude-code',
                model: 'claude-sonnet-4-5',
                systemPrompt: 'sys',
                userPrompt: 'usr',
                teamId: $this->team->id,
                agentId: $agent?->id,
            ));
            $this->assertFalse($fail, 'the run was expected to fail');
        } catch (RuntimeException $e) {
            if (! $fail) {
                throw $e;
            }
        }

        return json_decode((string) file_get_contents($this->dir.'/seen.json'), true);
    }

    /**
     * @param  array<string, mixed>  $config
     */
    private function makeAgent(array $config = []): Agent
    {
        return Agent::factory()->create(['team_id' => $this->team->id, 'config' => $config]);
    }

    /**
     * @return list<mixed>
     */
    private function proposedRules(): array
    {
        return ActionProposal::withoutGlobalScopes()
            ->where('target_type', CreatePermissionDenialProposalsAction::TARGET_TYPE)
            ->get()
            ->map(fn (ActionProposal $p) => $p->payload['rule'] ?? null)
            ->values()
            ->all();
    }

    /**
     * @return list<string>
     */
    private function refusalLogs(): array
    {
        return glob(sys_get_temp_dir().'/fleetq-refusals-*') ?: [];
    }

    public function test_an_ask_command_creates_one_proposal_without_permission_denials(): void
    {
        $before = $this->refusalLogs();

        $seen = $this->runAgent($this->makeAgent(), ['git push origin main', 'git push', 'ls']);

        $this->assertSame([2, 2, 0], $seen['codes']);
        $this->assertSame(['Bash(git push:*)'], $this->proposedRules());
        $this->assertSame($before, $this->refusalLogs());
    }

    public function test_refusals_are_kept_when_the_run_fails(): void
    {
        $before = $this->refusalLogs();

        $this->runAgent($this->makeAgent(), ['git push'], fail: true);

        $this->assertSame(['Bash(git push:*)'], $this->proposedRules());
        $this->assertSame($before, $this->refusalLogs());
    }

    public function test_both_sources_give_one_proposal(): void
    {
        $this->runAgent($this->makeAgent(), ['git push'], [
            ['tool_name' => 'Bash', 'tool_input' => ['command' => 'git push']],
        ]);

        $this->assertSame(['Bash(git push:*)'], $this->proposedRules());
    }

    public function test_a_blocked_command_creates_no_proposal(): void
    {
        $seen = $this->runAgent($this->makeAgent(), ['sudo ls']);

        $this->assertSame([2], $seen['codes']);
        $this->assertSame([], $this->proposedRules());
    }

    public function test_an_approved_grant_lets_the_next_run_through(): void
    {
        $agent = $this->makeAgent([ClaudeCodeSettingsBuilder::GRANTS_CONFIG_KEY => ['allow' => ['Bash(git push:*)']]]);

        $this->assertSame([0], $this->runAgent($agent, ['git push'])['codes']);
        $this->assertSame([], $this->proposedRules());
    }

    public function test_a_failing_agent_lookup_denies_the_shell(): void
    {
        $agent = $this->makeAgent();
        Agent::retrieved(fn () => throw new RuntimeException('lookup failed'));

        $seen = $this->runAgent($agent, []);
        Agent::flushEventListeners();

        $this->assertNotContains('Bash', $seen['settings']['permissions']['allow']);
        $this->assertContains('Bash', $seen['settings']['permissions']['deny']);
        $this->assertContains('Monitor', $seen['settings']['permissions']['deny']);
    }
}

<?php

namespace Tests\Feature\Infrastructure\AI;

use App\Domain\Agent\Models\Agent;
use App\Domain\Approval\Actions\CreatePermissionDenialProposalsAction;
use App\Domain\Approval\Models\ActionProposal;
use App\Domain\Audit\Models\AuditEntry;
use App\Domain\Shared\Models\Team;
use App\Domain\Tool\Enums\ToolStatus;
use App\Domain\Tool\Enums\ToolType;
use App\Domain\Tool\Models\Tool;
use App\Infrastructure\AI\DTOs\AiRequestDTO;
use App\Infrastructure\AI\Exceptions\VpsLocalAgentException;
use App\Infrastructure\AI\Gateways\LocalAgentGateway;
use App\Infrastructure\AI\Services\ClaudeCodeVpsConcurrencyCap;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Redis;
use Symfony\Component\Process\Process;
use Tests\TestCase;

class LocalAgentGatewayVpsTest extends TestCase
{
    use RefreshDatabase;

    private string $shimDir;

    private string $shimPath;

    protected function setUp(): void
    {
        parent::setUp();

        $this->shimDir = sys_get_temp_dir().'/claude-shim-'.bin2hex(random_bytes(4));
        @mkdir($this->shimDir, 0755, true);
        $this->shimPath = $this->shimDir.'/claude';

        config(['local_agents.enabled' => true]);
        config(['local_agents.vps.oauth_token' => 'sk-ant-oat-test']);
        config(['local_agents.vps.binary_path' => $this->shimPath]);
        config(['local_agents.vps.max_concurrency_per_team' => 2]);
        config(['local_agents.vps.timeout_seconds' => 30]);
        config(['llm_providers.claude-code-vps' => [
            'name' => 'Claude Code (VPS)',
            'local' => true,
            'vps' => true,
            'agent_key' => 'claude-code-vps',
            'models' => [
                'claude-sonnet-4-5' => ['label' => 'Claude Sonnet 4.5', 'input_cost' => 0, 'output_cost' => 0],
            ],
        ]]);

        Redis::connection('locks')->flushdb();
    }

    protected function tearDown(): void
    {
        Redis::connection('locks')->flushdb();

        if (is_dir($this->shimDir)) {
            foreach (scandir($this->shimDir) as $f) {
                if ($f !== '.' && $f !== '..') {
                    @unlink($this->shimDir.'/'.$f);
                }
            }
            @rmdir($this->shimDir);
        }

        parent::tearDown();
    }

    public function test_super_admin_executes_via_vps_path_and_writes_audit(): void
    {
        $this->writeShim(<<<'SH'
#!/bin/sh
echo '{"type":"assistant","message":{"content":[{"type":"text","text":"Hello from shim"}]}}'
echo "TOKEN=${CLAUDE_CODE_OAUTH_TOKEN}" >&2
exit 0
SH);

        $user = User::factory()->create(['is_super_admin' => true]);
        $team = $this->createTeam(false, $user);

        $gateway = app(LocalAgentGateway::class);
        $response = $gateway->complete(new AiRequestDTO(
            provider: 'claude-code-vps',
            model: 'claude-sonnet-4-5',
            systemPrompt: 'You are helpful.',
            userPrompt: 'Hi',
            userId: $user->id,
            teamId: $team->id,
        ));

        $this->assertStringContainsString('Hello from shim', $response->content);
        $this->assertSame('claude-code-vps', $response->provider);
        $this->assertSame(0, $response->usage->costCredits);

        $audit = AuditEntry::withoutGlobalScopes()
            ->where('event', 'claude_code_vps.invoke')
            ->first();
        $this->assertNotNull($audit);
        $this->assertSame($team->id, $audit->getAttribute('team_id'));
        $this->assertSame($user->id, $audit->user_id);
        $this->assertSame(0, $this->props($audit)['exit_code']);
    }

    private function runAndGetAudit(string $shim, ?string $purpose = null): AuditEntry
    {
        $this->writeShim($shim);
        $user = User::factory()->create(['is_super_admin' => true]);
        $team = $this->createTeam(false, $user);

        app(LocalAgentGateway::class)->complete(new AiRequestDTO(
            provider: 'claude-code-vps',
            model: 'claude-sonnet-4-5',
            systemPrompt: 'sys',
            userPrompt: 'usr',
            userId: $user->id,
            teamId: $team->id,
            purpose: $purpose,
        ));

        return AuditEntry::withoutGlobalScopes()->where('event', 'claude_code_vps.invoke')->firstOrFail();
    }

    public function test_audit_records_builtin_tool_calls_names_only(): void
    {
        $audit = $this->runAndGetAudit(<<<'SH'
#!/bin/sh
echo '{"type":"assistant","message":{"content":[{"type":"tool_use","name":"Bash","input":{"command":"echo SECRET"}},{"type":"tool_use","name":"mcp__fleetq__x","input":{}}]}}'
echo '{"type":"assistant","message":{"content":[{"type":"tool_use","name":"Read","input":{}}]}}'
SH);

        $this->assertSame(['Bash', 'Read'], $this->props($audit)['builtin_tool_calls']);
        $this->assertArrayNotHasKey('builtin_tool_calls_truncated', $this->props($audit));
        $this->assertStringNotContainsString('SECRET', json_encode($this->props($audit)));
    }

    public function test_audit_records_bash_programs_without_arguments(): void
    {
        $audit = $this->runAndGetAudit(<<<'SH'
#!/bin/sh
echo '{"type":"assistant","message":{"content":[{"type":"tool_use","name":"Bash","input":{"command":"TOK=FAKE_SECRET /usr/bin/curl -H FAKE_SECRET http://x"}},{"type":"tool_use","name":"Bash","input":{"command":""}},{"type":"tool_use","name":"Read","input":{}}]}}'
SH);

        $this->assertSame(['curl', '?'], $this->props($audit)['bash_programs']);
        $this->assertArrayNotHasKey('bash_programs_truncated', $this->props($audit));
        $this->assertStringNotContainsString('FAKE_SECRET', json_encode($this->props($audit)));
    }

    public function test_audit_has_empty_bash_programs_when_no_bash_calls(): void
    {
        $audit = $this->runAndGetAudit("#!/bin/sh\necho '{\"type\":\"assistant\",\"message\":{\"content\":[{\"type\":\"text\",\"text\":\"ok\"}]}}'");

        $this->assertSame([], $this->props($audit)['bash_programs']);
    }

    public function test_audit_has_empty_builtin_list_when_parsed_without_builtins(): void
    {
        $audit = $this->runAndGetAudit("#!/bin/sh\necho '{\"type\":\"assistant\",\"message\":{\"content\":[{\"type\":\"text\",\"text\":\"ok\"}]}}'");

        $this->assertArrayHasKey('builtin_tool_calls', $this->props($audit));
        $this->assertSame([], $this->props($audit)['builtin_tool_calls']);
    }

    public function test_audit_omits_builtin_key_for_assistant_runs(): void
    {
        $audit = $this->runAndGetAudit(
            "#!/bin/sh\necho '{\"type\":\"assistant\",\"message\":{\"content\":[{\"type\":\"tool_use\",\"name\":\"Bash\",\"input\":{}}]}}'",
            'platform_assistant',
        );

        $this->assertArrayNotHasKey('builtin_tool_calls', $this->props($audit));
        $this->assertArrayNotHasKey('bash_programs', $this->props($audit));
    }

    public function test_audit_omits_builtin_key_when_stdout_empty(): void
    {
        $this->writeShim("#!/bin/sh\necho boom >&2\nexit 1");
        $user = User::factory()->create(['is_super_admin' => true]);
        $team = $this->createTeam(false, $user);

        try {
            app(LocalAgentGateway::class)->complete(new AiRequestDTO(
                provider: 'claude-code-vps',
                model: 'claude-sonnet-4-5',
                systemPrompt: 'sys',
                userPrompt: 'usr',
                userId: $user->id,
                teamId: $team->id,
            ));
            $this->fail('expected exception');
        } catch (\RuntimeException) {
        }

        $audit = AuditEntry::withoutGlobalScopes()->where('event', 'claude_code_vps.invoke')->firstOrFail();
        $this->assertArrayNotHasKey('builtin_tool_calls', $this->props($audit));
    }

    public function test_denied_user_cannot_invoke_vps_path(): void
    {
        $this->writeShim("#!/bin/sh\necho '{\"type\":\"assistant\",\"message\":{\"content\":[{\"type\":\"text\",\"text\":\"x\"}]}}'");

        $user = User::factory()->create(['is_super_admin' => false]);
        $team = $this->createTeam(false, $user);

        $this->expectException(VpsLocalAgentException::class);
        $this->expectExceptionMessage('not available');

        app(LocalAgentGateway::class)->complete(new AiRequestDTO(
            provider: 'claude-code-vps',
            model: 'claude-sonnet-4-5',
            systemPrompt: 'sys',
            userPrompt: 'usr',
            userId: $user->id,
            teamId: $team->id,
        ));
    }

    public function test_concurrency_cap_blocks_third_call(): void
    {
        $this->writeShim("#!/bin/sh\necho '{\"type\":\"assistant\",\"message\":{\"content\":[{\"type\":\"text\",\"text\":\"x\"}]}}'");

        $user = User::factory()->create(['is_super_admin' => true]);
        $team = $this->createTeam(false, $user);

        $cap = app(ClaudeCodeVpsConcurrencyCap::class);
        $cap->acquire($team->id);
        $cap->acquire($team->id);

        $this->expectException(VpsLocalAgentException::class);
        $this->expectExceptionMessage('concurrency cap');

        app(LocalAgentGateway::class)->complete(new AiRequestDTO(
            provider: 'claude-code-vps',
            model: 'claude-sonnet-4-5',
            systemPrompt: 'sys',
            userPrompt: 'usr',
            userId: $user->id,
            teamId: $team->id,
        ));
    }

    public function test_missing_binary_throws(): void
    {
        // Do NOT write a shim this time.
        $user = User::factory()->create(['is_super_admin' => true]);
        $team = $this->createTeam(false, $user);

        $this->expectException(VpsLocalAgentException::class);
        $this->expectExceptionMessage('binary not found');

        app(LocalAgentGateway::class)->complete(new AiRequestDTO(
            provider: 'claude-code-vps',
            model: 'claude-sonnet-4-5',
            systemPrompt: 'sys',
            userPrompt: 'usr',
            userId: $user->id,
            teamId: $team->id,
        ));
    }

    public function test_cap_is_released_after_success_so_next_call_succeeds(): void
    {
        $this->writeShim(<<<'SH'
#!/bin/sh
echo '{"type":"assistant","message":{"content":[{"type":"text","text":"ok"}]}}'
SH);

        $user = User::factory()->create(['is_super_admin' => true]);
        $team = $this->createTeam(false, $user);

        $request = new AiRequestDTO(
            provider: 'claude-code-vps',
            model: 'claude-sonnet-4-5',
            systemPrompt: 'sys',
            userPrompt: 'usr',
            userId: $user->id,
            teamId: $team->id,
        );

        app(LocalAgentGateway::class)->complete($request);
        app(LocalAgentGateway::class)->complete($request);
        app(LocalAgentGateway::class)->complete($request);

        $this->assertSame(
            0,
            app(ClaudeCodeVpsConcurrencyCap::class)->activeCount($team->id),
            'cap must be released after each successful call',
        );
    }

    public function test_repo_build_audit_records_shell_changed_files_and_new_commits(): void
    {
        $repo = $this->makeTempDir('vps-git-repo-');
        try {
            $this->gitIn($repo, ['init', '-q', '-b', 'main']);
            $this->gitIn($repo, ['config', 'user.email', 'test@example.com']);
            $this->gitIn($repo, ['config', 'user.name', 'Test']);
            $this->gitIn($repo, ['config', 'commit.gpgsign', 'false']);
            file_put_contents($repo.'/README.md', "init\n");
            $this->gitIn($repo, ['add', '-A']);
            $this->gitIn($repo, ['commit', '-q', '-m', 'init']);

            $audit = $this->runRepoBuild($repo, <<<'SH'
#!/bin/sh
echo "edited" > worktree.txt
echo "committed" > committed.txt
git add committed.txt
git -c user.email=agent@example.com -c user.name=Agent -c commit.gpgsign=false commit -q -m agent
echo '{"type":"assistant","message":{"content":[{"type":"text","text":"done"}]}}'
SH);

            $head = trim($this->gitIn($repo, ['rev-parse', 'HEAD']));
            $this->assertSame([$head], $this->props($audit)['new_commits'] ?? null);
            $this->assertEqualsCanonicalizing([
                ['path' => 'committed.txt', 'source' => 'commit'],
                ['path' => 'worktree.txt', 'source' => 'worktree'],
            ], $this->props($audit)['changed_files'] ?? null);
            $this->assertArrayNotHasKey('changed_files_truncated', $this->props($audit));
            $this->assertStringNotContainsString('edited', json_encode($this->props($audit)));
        } finally {
            $this->removeDir($repo);
        }
    }

    public function test_repo_build_in_non_git_directory_omits_git_keys(): void
    {
        $dir = $this->makeTempDir('vps-plain-dir-');
        try {
            $audit = $this->runRepoBuild($dir, <<<'SH'
#!/bin/sh
echo "x" > file.txt
echo '{"type":"assistant","message":{"content":[{"type":"text","text":"done"}]}}'
SH);

            $this->assertFileExists($dir.'/file.txt');
            $this->assertSame(0, $this->props($audit)['exit_code']);
            $this->assertArrayNotHasKey('changed_files', $this->props($audit));
            $this->assertArrayNotHasKey('new_commits', $this->props($audit));
        } finally {
            $this->removeDir($dir);
        }
    }

    public function test_non_repo_build_audit_has_no_git_keys(): void
    {
        $audit = $this->runAndGetAudit(<<<'SH'
#!/bin/sh
git init -q . >/dev/null
echo "x" > file.txt
echo '{"type":"assistant","message":{"content":[{"type":"text","text":"ok"}]}}'
SH);

        $this->assertArrayHasKey('builtin_tool_calls', $this->props($audit));
        $this->assertArrayNotHasKey('changed_files', $this->props($audit));
        $this->assertArrayNotHasKey('new_commits', $this->props($audit));
    }

    private function runRepoBuild(string $workingDirectory, string $shim): AuditEntry
    {
        $this->writeShim($shim);
        $user = User::factory()->create(['is_super_admin' => true]);
        $team = $this->createTeam(false, $user);

        app(LocalAgentGateway::class)->complete(new AiRequestDTO(
            provider: 'claude-code-vps',
            model: 'claude-sonnet-4-5',
            systemPrompt: 'sys',
            userPrompt: 'usr',
            userId: $user->id,
            teamId: $team->id,
            workingDirectory: $workingDirectory,
        ));

        return AuditEntry::withoutGlobalScopes()->where('event', 'claude_code_vps.invoke')->firstOrFail();
    }

    /**
     * @return array<string, mixed>
     */
    private function props(AuditEntry $audit): array
    {
        $properties = $audit->getAttribute('properties');

        return is_array($properties) ? $properties : [];
    }

    private function makeTempDir(string $prefix): string
    {
        $dir = sys_get_temp_dir().'/'.$prefix.bin2hex(random_bytes(6));
        mkdir($dir, 0700, true);

        return $dir;
    }

    private function removeDir(string $dir): void
    {
        (new Process(['rm', '-rf', $dir]))->run();
    }

    /**
     * @param  list<string>  $args
     */
    private function gitIn(string $dir, array $args): string
    {
        $process = new Process(array_merge(['git'], $args), $dir);
        $process->mustRun();

        return $process->getOutput();
    }

    private function writeShim(string $script): void
    {
        file_put_contents($this->shimPath, $script);
        chmod($this->shimPath, 0755);
    }

    private function createTeam(bool $allowed, User $owner): Team
    {
        return Team::create([
            'name' => 'Test team '.bin2hex(random_bytes(3)),
            'slug' => 'test-'.bin2hex(random_bytes(3)),
            'owner_id' => $owner->id,
            'claude_code_vps_allowed' => $allowed,
        ]);
    }

    /**
     * Shim that copies ${HOME}/.claude.json (if any) into a side-file
     * the test reads back to assert what the gateway wrote.
     */
    private function writeMcpProbeShim(string $sidecarPath): void
    {
        $this->writeShim(<<<SH
#!/bin/sh
echo '{"type":"assistant","message":{"content":[{"type":"text","text":"ok"}]}}'
if [ -f "\$HOME/.claude.json" ]; then
    cat "\$HOME/.claude.json" > {$sidecarPath}
else
    echo "MISSING" > {$sidecarPath}
fi
SH);
    }

    public function test_agent_call_writes_claude_mcp_config_with_attached_http_tool(): void
    {
        $sidecar = $this->shimDir.'/mcp-config-probe.json';
        $this->writeMcpProbeShim($sidecar);

        $user = User::factory()->create(['is_super_admin' => true]);
        $team = $this->createTeam(true, $user);

        $tool = Tool::factory()->create([
            'team_id' => $team->id,
            'slug' => 'fleetq_platform_mcp',
            'type' => ToolType::McpHttp,
            'status' => ToolStatus::Active,
            'transport_config' => [
                'url' => 'http://nginx',
                'headers' => ['Authorization' => 'Bearer test-key'],
            ],
            'credentials' => [],
        ]);

        $agent = Agent::factory()->create([
            'team_id' => $team->id,
            'provider' => 'claude-code-vps',
            'model' => 'claude-sonnet-4-5',
        ]);
        $agent->tools()->attach($tool->id);

        app(LocalAgentGateway::class)->complete(new AiRequestDTO(
            provider: 'claude-code-vps',
            model: 'claude-sonnet-4-5',
            systemPrompt: 'sys',
            userPrompt: 'usr',
            userId: $user->id,
            teamId: $team->id,
            agentId: $agent->id,
        ));

        $this->assertFileExists($sidecar);
        $written = json_decode((string) file_get_contents($sidecar), true);

        $this->assertIsArray($written, 'shim should have copied a JSON file');
        $this->assertArrayHasKey('mcpServers', $written);
        $this->assertArrayHasKey('fleetq_platform_mcp', $written['mcpServers']);
        $this->assertSame('http', $written['mcpServers']['fleetq_platform_mcp']['type']);
        // URL gets `/mcp` appended (same convention McpHttpClient uses cloud-side).
        $this->assertSame('http://nginx/mcp', $written['mcpServers']['fleetq_platform_mcp']['url']);
    }

    public function test_agent_call_with_no_attached_tools_writes_no_config(): void
    {
        $sidecar = $this->shimDir.'/mcp-config-probe.json';
        $this->writeMcpProbeShim($sidecar);

        $user = User::factory()->create(['is_super_admin' => true]);
        $team = $this->createTeam(true, $user);

        $agent = Agent::factory()->create([
            'team_id' => $team->id,
            'provider' => 'claude-code-vps',
            'model' => 'claude-sonnet-4-5',
        ]);

        app(LocalAgentGateway::class)->complete(new AiRequestDTO(
            provider: 'claude-code-vps',
            model: 'claude-sonnet-4-5',
            systemPrompt: 'sys',
            userPrompt: 'usr',
            userId: $user->id,
            teamId: $team->id,
            agentId: $agent->id,
        ));

        $this->assertFileExists($sidecar);
        $this->assertSame('MISSING', trim((string) file_get_contents($sidecar)));
    }

    public function test_request_with_no_agent_id_writes_no_config(): void
    {
        $sidecar = $this->shimDir.'/mcp-config-probe.json';
        $this->writeMcpProbeShim($sidecar);

        $user = User::factory()->create(['is_super_admin' => true]);
        $team = $this->createTeam(true, $user);

        app(LocalAgentGateway::class)->complete(new AiRequestDTO(
            provider: 'claude-code-vps',
            model: 'claude-sonnet-4-5',
            systemPrompt: 'sys',
            userPrompt: 'usr',
            userId: $user->id,
            teamId: $team->id,
            // no agentId
        ));

        $this->assertSame('MISSING', trim((string) file_get_contents($sidecar)));
    }

    public function test_assistant_call_does_not_write_claude_mcp_config(): void
    {
        $sidecar = $this->shimDir.'/mcp-config-probe.json';
        $this->writeMcpProbeShim($sidecar);

        $user = User::factory()->create(['is_super_admin' => true]);
        $team = $this->createTeam(true, $user);

        // Even with an agent that has tools, assistant path should bypass the bridge.
        $tool = Tool::factory()->create([
            'team_id' => $team->id,
            'slug' => 'fleetq_platform_mcp',
            'type' => ToolType::McpHttp,
            'status' => ToolStatus::Active,
            'transport_config' => ['url' => 'http://nginx'],
            'credentials' => [],
        ]);
        $agent = Agent::factory()->create([
            'team_id' => $team->id,
            'provider' => 'claude-code-vps',
            'model' => 'claude-sonnet-4-5',
        ]);
        $agent->tools()->attach($tool->id);

        app(LocalAgentGateway::class)->complete(new AiRequestDTO(
            provider: 'claude-code-vps',
            model: 'claude-sonnet-4-5',
            systemPrompt: 'sys',
            userPrompt: 'usr',
            userId: $user->id,
            teamId: $team->id,
            agentId: $agent->id,
            purpose: 'platform_assistant',
        ));

        $this->assertSame('MISSING', trim((string) file_get_contents($sidecar)));
    }

    /**
     * Shim that writes its argv (one argument per line) into a side-file.
     */
    private function writeArgvProbeShim(string $sidecarPath, string $stdoutLine = '{"type":"assistant","message":{"content":[{"type":"text","text":"ok"}]}}'): void
    {
        $this->writeShim("#!/bin/sh\nprintf '%s\\n' \"\$@\" > ".escapeshellarg($sidecarPath)."\necho ".escapeshellarg($stdoutLine)."\n");
    }

    /**
     * @return list<string>
     */
    private function readArgv(string $sidecarPath): array
    {
        $this->assertFileExists($sidecarPath);

        return explode("\n", rtrim((string) file_get_contents($sidecarPath), "\n"));
    }

    /**
     * @param  list<string>  $argv
     * @return array{permissions: array{allow: list<string>, deny: list<string>}}
     */
    private function settingsFromArgv(array $argv): array
    {
        $at = array_search('--settings', $argv, true);
        $this->assertIsInt($at, '--settings missing from argv');
        $decoded = json_decode($argv[$at + 1], true);
        $this->assertIsArray($decoded);

        return $decoded;
    }

    /**
     * @param  array<string, mixed>  $agentConfig
     */
    private function makeVpsAgent(Team $team, array $agentConfig = []): Agent
    {
        return Agent::factory()->create([
            'team_id' => $team->id,
            'provider' => 'claude-code-vps',
            'model' => 'claude-sonnet-4-5',
            'config' => $agentConfig,
        ]);
    }

    private function runVpsAgent(User $user, Team $team, ?string $agentId, ?string $workingDirectory = null): string
    {
        return app(LocalAgentGateway::class)->complete(new AiRequestDTO(
            provider: 'claude-code-vps',
            model: 'claude-sonnet-4-5',
            systemPrompt: 'sys',
            userPrompt: 'usr',
            userId: $user->id,
            teamId: $team->id,
            agentId: $agentId,
            workingDirectory: $workingDirectory,
        ))->content;
    }

    public function test_agent_run_passes_dont_ask_and_agent_settings_not_skip_permissions(): void
    {
        $sidecar = $this->shimDir.'/argv-probe.txt';
        $this->writeArgvProbeShim($sidecar);

        $user = User::factory()->create(['is_super_admin' => true]);
        $team = $this->createTeam(true, $user);

        $tool = Tool::factory()->create([
            'team_id' => $team->id,
            'slug' => 'fleetq_platform_mcp',
            'type' => ToolType::McpHttp,
            'status' => ToolStatus::Active,
            'transport_config' => ['url' => 'http://nginx'],
            'credentials' => [],
        ]);
        $agent = $this->makeVpsAgent($team);
        $agent->tools()->attach($tool->id);

        $this->runVpsAgent($user, $team, $agent->id);

        $argv = $this->readArgv($sidecar);
        $this->assertNotContains('--dangerously-skip-permissions', $argv);
        $modeAt = array_search('--permission-mode', $argv, true);
        $this->assertIsInt($modeAt);
        $this->assertSame('dontAsk', $argv[$modeAt + 1]);
        $this->assertContains('-p', $argv);
        $this->assertContains('stream-json', $argv);

        $settings = $this->settingsFromArgv($argv);
        $this->assertContains('Read', $settings['permissions']['allow']);
        $this->assertContains('Bash', $settings['permissions']['allow']);
        $this->assertContains('mcp__fleetq_platform_mcp', $settings['permissions']['allow']);
        $this->assertContains('Bash(sudo:*)', $settings['permissions']['deny']);

        $modelAt = array_search('--model', $argv, true);
        $this->assertIsInt($modelAt);
        $this->assertSame('claude-sonnet-4-5', $argv[$modelAt + 1]);
    }

    public function test_agent_with_shell_off_gets_no_bash_allow_rule(): void
    {
        $sidecar = $this->shimDir.'/argv-probe.txt';
        $this->writeArgvProbeShim($sidecar);

        $user = User::factory()->create(['is_super_admin' => true]);
        $team = $this->createTeam(true, $user);
        $agent = $this->makeVpsAgent($team, ['allow_shell' => false]);

        $this->runVpsAgent($user, $team, $agent->id);

        $settings = $this->settingsFromArgv($this->readArgv($sidecar));
        $this->assertNotContains('Bash', $settings['permissions']['allow']);
        $this->assertContains('Read', $settings['permissions']['allow']);
    }

    public function test_repo_build_allows_edit_and_write_in_the_working_directory(): void
    {
        $sidecar = $this->shimDir.'/argv-probe.txt';
        $this->writeArgvProbeShim($sidecar);

        $user = User::factory()->create(['is_super_admin' => true]);
        $team = $this->createTeam(true, $user);
        $agent = $this->makeVpsAgent($team);

        $dir = $this->makeTempDir('vps-perm-dir-');
        try {
            $this->runVpsAgent($user, $team, $agent->id, $dir);

            $real = (string) realpath($dir);
            $settings = $this->settingsFromArgv($this->readArgv($sidecar));
            $this->assertContains('Edit(//'.ltrim($real, '/').'/**)', $settings['permissions']['allow']);
            $this->assertContains('Write(//'.ltrim($real, '/').'/**)', $settings['permissions']['allow']);
        } finally {
            $this->removeDir($dir);
        }
    }

    public function test_skip_permissions_in_configured_flags_is_removed(): void
    {
        config(['local_agents.agents.claude-code-vps.execute_flags' => ['-p', '--output-format', 'stream-json', '--verbose', '--dangerously-skip-permissions']]);

        $sidecar = $this->shimDir.'/argv-probe.txt';
        $this->writeArgvProbeShim($sidecar);

        $user = User::factory()->create(['is_super_admin' => true]);
        $team = $this->createTeam(true, $user);

        $this->runVpsAgent($user, $team, null);

        $argv = $this->readArgv($sidecar);
        $this->assertNotContains('--dangerously-skip-permissions', $argv);
        $modeAt = array_search('--permission-mode', $argv, true);
        $this->assertIsInt($modeAt);
        $this->assertSame('dontAsk', $argv[$modeAt + 1]);
    }

    public function test_permission_denial_creates_approval_proposal(): void
    {
        $sidecar = $this->shimDir.'/argv-probe.txt';
        $this->writeArgvProbeShim($sidecar, '{"type":"result","result":"done","permission_denials":[{"tool_name":"Bash","tool_input":{"command":"npm test"}}]}');

        $user = User::factory()->create(['is_super_admin' => true]);
        $team = $this->createTeam(true, $user);
        $agent = $this->makeVpsAgent($team);

        $content = $this->runVpsAgent($user, $team, $agent->id);

        $this->assertSame('done', $content);
        $proposals = ActionProposal::withoutGlobalScopes()
            ->where('team_id', $team->id)
            ->where('target_type', CreatePermissionDenialProposalsAction::TARGET_TYPE)
            ->get();
        $this->assertCount(1, $proposals);
        $proposal = $proposals->first();
        $this->assertNotNull($proposal);
        $this->assertSame($agent->id, $proposal->target_id);
        $this->assertSame('Bash(npm:*)', $proposal->payload['rule'] ?? null);
        $this->assertStringNotContainsString('npm test', json_encode($proposal->payload) ?: '');
    }

    public function test_vps_run_receives_the_command_rule_hook_and_proposes_refused_ask_rules(): void
    {
        $sidecar = $this->shimDir.'/hook-probe.json';
        $this->writeShim('#!'.PHP_BINARY."\n<?php\n\$sidecar = ".var_export($sidecar, true).";\n".<<<'PHP'
$settings = json_decode($argv[array_search('--settings', $argv, true) + 1], true);
$hook = $settings['hooks']['PreToolUse'][0]['hooks'][0]['command'];
$process = proc_open(['sh', '-c', $hook], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
fwrite($pipes[0], json_encode(['tool_name' => 'Bash', 'tool_input' => ['command' => 'git push']]));
fclose($pipes[0]);
stream_get_contents($pipes[1]);
stream_get_contents($pipes[2]);
$code = proc_close($process);
$home = getenv('HOME');
file_put_contents($sidecar, json_encode(['code' => $code, 'home' => $home, 'log_in_home' => str_contains($hook, $home.'/')]));
echo json_encode(['type' => 'result', 'result' => 'done']);
PHP);

        $user = User::factory()->create(['is_super_admin' => true]);
        $team = $this->createTeam(true, $user);
        $agent = $this->makeVpsAgent($team);

        $this->assertSame('done', $this->runVpsAgent($user, $team, $agent->id));

        $seen = json_decode((string) file_get_contents($sidecar), true);
        $this->assertSame(2, $seen['code']);
        $this->assertTrue($seen['log_in_home']);
        $this->assertDirectoryDoesNotExist($seen['home']);

        $proposal = ActionProposal::withoutGlobalScopes()
            ->where('target_type', CreatePermissionDenialProposalsAction::TARGET_TYPE)
            ->sole();
        $this->assertSame('Bash(git push:*)', $proposal->payload['rule'] ?? null);
    }

    public function test_denial_without_agent_id_creates_no_proposal_and_run_succeeds(): void
    {
        $sidecar = $this->shimDir.'/argv-probe.txt';
        $this->writeArgvProbeShim($sidecar, '{"type":"result","result":"done","permission_denials":[{"tool_name":"Bash","tool_input":{"command":"npm test"}}]}');

        $user = User::factory()->create(['is_super_admin' => true]);
        $team = $this->createTeam(true, $user);

        $content = $this->runVpsAgent($user, $team, null);

        $this->assertSame('done', $content);
        $this->assertSame(0, ActionProposal::withoutGlobalScopes()
            ->where('target_type', CreatePermissionDenialProposalsAction::TARGET_TYPE)
            ->count());
    }
}

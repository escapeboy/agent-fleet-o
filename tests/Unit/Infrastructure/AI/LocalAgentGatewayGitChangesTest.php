<?php

namespace Tests\Unit\Infrastructure\AI;

use App\Infrastructure\AI\DTOs\AiRequestDTO;
use App\Infrastructure\AI\Gateways\LocalAgentGateway;
use App\Infrastructure\AI\Services\LocalAgentDiscovery;
use App\Infrastructure\AI\Services\LocalRunWorkdirChanges;
use Mockery;
use Mockery\MockInterface;
use Symfony\Component\Process\Process;
use Tests\TestCase;

class LocalAgentGatewayGitChangesTest extends TestCase
{
    private const AGENT_ID = '0195f2a4-0000-7000-8000-000000000002';

    private string $dir;

    private string $repo;

    private LocalAgentGateway $gateway;

    protected function setUp(): void
    {
        parent::setUp();

        $this->dir = sys_get_temp_dir().'/git-changes-test-'.uniqid();
        mkdir($this->dir);
        $this->repo = $this->dir.'/repo';
        mkdir($this->repo);

        $git = 'git -c user.email=t@example.com -c user.name=T -c commit.gpgsign=false';
        $this->sh(['git', 'init', '-q', '-b', 'main'], $this->repo);
        file_put_contents($this->repo.'/README.md', "one\n");
        $this->sh(['git', 'add', '.'], $this->repo);
        $this->sh(['git', '-c', 'user.email=t@example.com', '-c', 'user.name=T', '-c', 'commit.gpgsign=false', 'commit', '-q', '-m', 'init'], $this->repo);

        $binary = $this->dir.'/claude';
        file_put_contents($binary, implode("\n", [
            '#!/bin/sh',
            'cat > /dev/null',
            'echo two >> README.md',
            $git.' commit -q -am edit',
            'echo new > extra.txt',
            'echo \'{"type":"result","result":"done","session_id":"s1"}\'',
            '',
        ]));
        chmod($binary, 0755);

        config(['local_agents.agents' => [
            'claude-code' => [
                'name' => 'Claude Code',
                'binary' => 'claude',
                'detect_command' => 'claude --version',
                'requires_env' => '',
                'capabilities' => [],
                'supported_modes' => ['sync'],
            ],
        ]]);
        config(['local_agents.timeout' => 20]);
        config(['local_agents.working_directory' => null]);

        /** @var LocalAgentDiscovery&MockInterface $discovery */
        $discovery = Mockery::mock(LocalAgentDiscovery::class);
        $discovery->shouldReceive('agentConfig')->andReturnUsing(fn ($k) => config("local_agents.agents.{$k}"));
        $discovery->shouldReceive('isBridgeMode')->andReturn(false);
        $discovery->shouldReceive('binaryPath')->with('claude-code')->andReturn($binary);

        $this->gateway = new LocalAgentGateway($discovery);
    }

    protected function tearDown(): void
    {
        $this->sh(['rm', '-rf', $this->dir], sys_get_temp_dir());
        parent::tearDown();
    }

    public function test_run_in_git_repo_records_commit_and_worktree_changes(): void
    {
        $response = $this->gateway->complete($this->request($this->repo, self::AGENT_ID));

        $this->assertSame('done', $response->content);
        $changes = app(LocalRunWorkdirChanges::class)->pull(self::AGENT_ID);

        $this->assertNotNull($changes);
        $this->assertContains(['path' => 'README.md', 'source' => 'commit'], $changes['changed_files']);
        $this->assertContains(['path' => 'extra.txt', 'source' => 'worktree'], $changes['changed_files']);
        $this->assertCount(1, $changes['new_commits']);
    }

    public function test_non_git_directory_records_nothing(): void
    {
        $plain = $this->dir.'/plain';
        mkdir($plain);

        $response = $this->gateway->complete($this->request($plain, self::AGENT_ID));

        $this->assertSame('done', $response->content);
        $this->assertNull(app(LocalRunWorkdirChanges::class)->pull(self::AGENT_ID));
    }

    public function test_base_path_fallback_records_nothing(): void
    {
        $response = $this->gateway->complete($this->request(null, self::AGENT_ID));

        $this->assertSame('done', $response->content);
        $this->assertNull(app(LocalRunWorkdirChanges::class)->pull(self::AGENT_ID));
    }

    public function test_request_without_agent_id_records_nothing(): void
    {
        $response = $this->gateway->complete($this->request($this->repo, null));

        $this->assertSame('done', $response->content);
        $this->assertNull(app(LocalRunWorkdirChanges::class)->pull(self::AGENT_ID));
    }

    private function request(?string $workdir, ?string $agentId): AiRequestDTO
    {
        return new AiRequestDTO(
            provider: 'local',
            model: 'claude-code',
            systemPrompt: 'You are the writer.',
            userPrompt: 'Write.',
            agentId: $agentId,
            purpose: 'agent.workflow_step',
            workingDirectory: $workdir,
        );
    }

    /**
     * @param  list<string>  $cmd
     */
    private function sh(array $cmd, string $cwd): void
    {
        $p = new Process($cmd, $cwd);
        $p->run();
    }
}

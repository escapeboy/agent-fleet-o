<?php

namespace Tests\Feature\Mcp;

use App\Domain\Agent\Actions\ExecuteAgentAction;
use App\Domain\Agent\Enums\AgentStatus;
use App\Domain\Agent\Models\Agent;
use App\Domain\Agent\Models\AgentExecution;
use App\Domain\Shared\Models\Team;
use App\Infrastructure\Auth\SanctumTokenIssuer;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Routing\Middleware\ThrottleRequestsWithRedis;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Mockery;
use Tests\TestCase;

/**
 * Per-agent MCP endpoint: /mcp/agents/{agent} serves one run_<slug> tool for an
 * agent with mcp_endpoint_enabled on, and 404s for everything else.
 */
class SingleAgentMcpEndpointTest extends TestCase
{
    use RefreshDatabase;

    private const LIST = ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list', 'params' => []];

    private User $user;

    private Team $team;

    private string $token;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware([ThrottleRequests::class, ThrottleRequestsWithRedis::class]);

        $this->user = User::factory()->create(['email_verified_at' => now()]);
        $this->team = Team::create([
            'name' => 'Endpoint Team',
            'slug' => 'endpoint-team',
            'owner_id' => $this->user->id,
            'settings' => [],
        ]);
        $this->user->update(['current_team_id' => $this->team->id]);
        $this->team->users()->attach($this->user, ['role' => 'owner']);

        Auth::forgetGuards();
        $this->token = SanctumTokenIssuer::create($this->user, 'pat')->plainTextToken;
    }

    private function agent(array $attributes = []): Agent
    {
        return Agent::factory()->create(array_merge([
            'team_id' => $this->team->id,
            'name' => 'Sales Bot',
            'slug' => 'sales-bot',
            'mcp_endpoint_enabled' => true,
        ], $attributes));
    }

    private function rpc(string $id, array $payload): TestResponse
    {
        return $this->withToken($this->token)->postJson('/mcp/agents/'.$id, $payload);
    }

    private function runTool(Agent $agent, array $arguments): TestResponse
    {
        return $this->rpc($agent->id, [
            'jsonrpc' => '2.0',
            'id' => 2,
            'method' => 'tools/call',
            'params' => ['name' => 'run_sales_bot', 'arguments' => $arguments],
        ]);
    }

    public function test_enabled_agent_lists_exactly_one_run_tool(): void
    {
        $agent = $this->agent();

        $response = $this->rpc($agent->id, self::LIST)->assertOk();

        $tools = $response->json('result.tools');
        $this->assertIsArray($tools);
        $this->assertCount(1, $tools);
        $this->assertSame('run_sales_bot', $tools[0]['name']);
        $this->assertContains('input', $tools[0]['inputSchema']['required'] ?? []);
    }

    public function test_agent_with_flag_off_returns_404(): void
    {
        $agent = $this->agent(['mcp_endpoint_enabled' => false]);

        $this->rpc($agent->id, self::LIST)->assertNotFound();
    }

    public function test_enabled_agent_of_another_team_returns_404(): void
    {
        $other = User::factory()->create();
        $otherTeam = Team::create([
            'name' => 'Other Team',
            'slug' => 'other-team',
            'owner_id' => $other->id,
            'settings' => [],
        ]);
        $agent = $this->agent(['team_id' => $otherTeam->id]);

        $this->rpc($agent->id, self::LIST)->assertNotFound();
    }

    public function test_unknown_or_non_uuid_id_returns_404(): void
    {
        $this->rpc((string) Str::uuid(), self::LIST)->assertNotFound();
        $this->rpc('not-a-uuid', self::LIST)->assertNotFound();
    }

    public function test_soft_deleted_agent_returns_404(): void
    {
        $agent = $this->agent();
        $agent->delete();

        $this->rpc($agent->id, self::LIST)->assertNotFound();
    }

    public function test_unauthenticated_request_returns_401(): void
    {
        $agent = $this->agent();

        // The passport guard needs a key pair to reject a request; keep it in config, not on disk.
        $key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        $this->assertNotFalse($key);
        openssl_pkey_export($key, $privateKey);
        config([
            'passport.private_key' => $privateKey,
            'passport.public_key' => openssl_pkey_get_details($key)['key'],
        ]);

        $this->postJson('/mcp/agents/'.$agent->id, self::LIST)->assertUnauthorized();
    }

    public function test_tools_call_runs_the_agent_and_returns_its_output(): void
    {
        $agent = $this->agent();
        $execution = new AgentExecution(['status' => 'completed']);

        $mock = Mockery::mock(ExecuteAgentAction::class);
        $mock->shouldReceive('execute')
            ->once()
            ->withArgs(function (...$args) use ($agent): bool {
                [$calledAgent, $input, $teamId, $userId] = $args;
                $triggeredBy = $args[9] ?? null;

                return $calledAgent instanceof Agent
                    && $calledAgent->id === $agent->id
                    && ($input['task'] ?? null) === 'hello'
                    && $teamId === $this->team->id
                    && $userId === (string) $this->user->id
                    && $triggeredBy === (string) $this->user->id;
            })
            ->andReturn(['execution' => $execution, 'output' => ['content' => 'done']]);
        $this->app->instance(ExecuteAgentAction::class, $mock);

        $response = $this->runTool($agent, ['input' => 'hello'])->assertOk();

        $this->assertNotTrue($response->json('result.isError'));
        $this->assertSame('done', $response->json('result.content.0.text'));
    }

    public function test_tools_call_on_disabled_agent_returns_disabled_error(): void
    {
        $agent = $this->agent(['status' => AgentStatus::Disabled]);

        $response = $this->runTool($agent, ['input' => 'hello'])->assertOk();

        $this->assertTrue($response->json('result.isError'));
        $this->assertStringContainsString(
            ExecuteAgentAction::DISABLED_ERROR,
            (string) $response->json('result.content.0.text'),
        );
        $this->assertSame(AgentStatus::Disabled, $agent->fresh()->status);
    }
}

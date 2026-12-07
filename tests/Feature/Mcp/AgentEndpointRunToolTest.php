<?php

namespace Tests\Feature\Mcp;

use App\Domain\Agent\Actions\ExecuteAgentAction;
use App\Domain\Agent\Models\Agent;
use App\Domain\Agent\Models\AgentExecution;
use App\Domain\Shared\Models\Team;
use App\Mcp\Tools\Agent\AgentEndpointRunTool;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Mockery;
use Mockery\MockInterface;
use Tests\TestCase;

class AgentEndpointRunToolTest extends TestCase
{
    use RefreshDatabase;

    private Team $team;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();

        $this->user = User::factory()->create();
        $this->team = Team::create([
            'name' => 'Run Tool Team',
            'slug' => 'run-tool-team',
            'owner_id' => $this->user->id,
            'settings' => [],
        ]);
        $this->user->update(['current_team_id' => $this->team->id]);
        $this->actingAs($this->user);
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

    /**
     * @param  array{execution: AgentExecution, output: mixed}|null  $result
     */
    private function executor(?array $result = null): ExecuteAgentAction
    {
        /** @var ExecuteAgentAction&MockInterface $mock */
        $mock = Mockery::mock(ExecuteAgentAction::class);
        if ($result === null) {
            $mock->shouldNotReceive('execute');
        } else {
            $mock->shouldReceive('execute')->once()->andReturn($result);
        }

        return $mock;
    }

    private function decode(Response $response): array
    {
        return json_decode((string) $response->content(), true);
    }

    public function test_tool_name_is_sanitised_from_slug(): void
    {
        $agent = $this->agent(['slug' => 'Sales Bot!']);

        $this->assertSame('run_sales_bot', (new AgentEndpointRunTool($agent, $this->executor()))->name());
    }

    public function test_empty_slug_falls_back_to_name(): void
    {
        $agent = $this->agent(['slug' => 'placeholder', 'name' => 'Research Helper']);
        $agent->slug = '';

        $this->assertSame('run_research_helper', (new AgentEndpointRunTool($agent, $this->executor()))->name());
    }

    public function test_tool_name_is_at_most_64_safe_characters(): void
    {
        $agent = $this->agent(['slug' => str_repeat('very-long-agent-slug-', 10)]);

        $name = (new AgentEndpointRunTool($agent, $this->executor()))->name();

        $this->assertLessThanOrEqual(64, strlen($name));
        $this->assertMatchesRegularExpression('/^[A-Za-z0-9_-]+$/', $name);
        $this->assertStringStartsWith('run_very_long_agent_slug', $name);
    }

    public function test_slug_without_usable_characters_gives_run_agent(): void
    {
        $agent = $this->agent(['slug' => '!!!', 'name' => '???']);

        $this->assertSame('run_agent', (new AgentEndpointRunTool($agent, $this->executor()))->name());
    }

    public function test_empty_input_is_an_invalid_argument(): void
    {
        $agent = $this->agent();

        $response = (new AgentEndpointRunTool($agent, $this->executor()))->handle(new Request(['input' => '  ']));

        $this->assertTrue($response->isError());
        $this->assertSame('INVALID_ARGUMENT', $this->decode($response)['error']['code']);
    }

    public function test_flag_turned_off_after_build_gives_not_found(): void
    {
        $agent = $this->agent();
        $tool = new AgentEndpointRunTool($agent, $this->executor());
        Agent::withoutGlobalScopes()->whereKey($agent->id)->update(['mcp_endpoint_enabled' => false]);

        $response = $tool->handle(new Request(['input' => 'hello']));

        $this->assertTrue($response->isError());
        $this->assertSame('NOT_FOUND', $this->decode($response)['error']['code']);
    }

    public function test_failed_run_returns_failed_precondition_with_reason_and_execution_id(): void
    {
        $agent = $this->agent();
        $execution = AgentExecution::create([
            'agent_id' => $agent->id,
            'team_id' => $this->team->id,
            'status' => 'failed',
            'input' => ['task' => 'hello'],
            'error_message' => 'Agent budget cap reached',
        ]);

        $response = (new AgentEndpointRunTool($agent, $this->executor(['execution' => $execution, 'output' => null])))
            ->handle(new Request(['input' => 'hello']));

        $this->assertTrue($response->isError());
        $error = $this->decode($response)['error'];
        $this->assertSame('FAILED_PRECONDITION', $error['code']);
        $this->assertStringContainsString('Agent budget cap reached', $error['message']);
        $this->assertStringContainsString((string) $execution->id, $error['message']);
    }

    public function test_degraded_run_is_reported_as_failure(): void
    {
        $agent = $this->agent();
        $execution = new AgentExecution(['status' => 'completed', 'quality_details' => ['degraded' => true]]);

        $response = (new AgentEndpointRunTool($agent, $this->executor(['execution' => $execution, 'output' => 'canned'])))
            ->handle(new Request(['input' => 'hello']));

        $this->assertTrue($response->isError());
    }

    public function test_array_output_without_content_is_json_encoded(): void
    {
        $agent = $this->agent();
        $execution = new AgentExecution(['status' => 'completed']);

        $response = (new AgentEndpointRunTool($agent, $this->executor(['execution' => $execution, 'output' => ['answer' => 42]])))
            ->handle(new Request(['input' => 'hello', 'context' => 'extra']));

        $this->assertFalse($response->isError());
        $this->assertSame('{"answer":42}', (string) $response->content());
    }
}

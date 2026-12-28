<?php

declare(strict_types=1);

namespace Tests\Feature\Mcp;

use App\Domain\Agent\Actions\ExecuteAgentAction;
use App\Domain\Agent\Enums\AgentHookPosition;
use App\Domain\Agent\Enums\AgentHookType;
use App\Domain\Agent\Models\Agent;
use App\Domain\Agent\Models\AgentHook;
use App\Domain\Shared\Models\Team;
use App\Infrastructure\AI\Contracts\AiGatewayInterface;
use App\Mcp\Tools\Agent\AgentHookCreateTool;
use App\Mcp\Tools\Agent\AgentHookDeleteTool;
use App\Mcp\Tools\Agent\AgentHookListTool;
use App\Mcp\Tools\Agent\AgentHookToggleTool;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Mockery;
use Mockery\MockInterface;
use Tests\TestCase;

class AgentHookToolsTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private Team $team;

    private Agent $agent;

    protected function setUp(): void
    {
        parent::setUp();

        $this->user = User::factory()->create();
        $this->team = Team::factory()->create(['owner_id' => $this->user->id]);
        $this->user->update(['current_team_id' => $this->team->id]);
        $this->team->users()->attach($this->user, ['role' => 'owner']);
        $this->actingAs($this->user);
        app()->instance('mcp.team_id', $this->team->id);

        $this->agent = Agent::factory()->create(['team_id' => $this->team->id]);
    }

    public function test_create_without_agent_id_makes_a_team_wide_hook_with_default_priority(): void
    {
        foreach ([[], ['agent_id' => ''], ['agent_id' => '   '], ['agent_id' => null]] as $i => $extra) {
            $response = app(AgentHookCreateTool::class)->handle(new Request($this->createArguments(['name' => "Hook {$i}"] + $extra)));

            $this->assertFalse($response->isError(), (string) $response->content());
            $hook = AgentHook::where('name', "Hook {$i}")->sole();
            $this->assertNull($hook->agent_id);
            $this->assertSame($this->team->id, $hook->team_id);
            $this->assertSame(100, $hook->priority);
            $this->assertTrue($hook->enabled);
            $this->assertSame("Hook 'Hook {$i}' created (ID: {$hook->id})", (string) $response->content());
        }
    }

    public function test_create_stores_agent_config_and_priority(): void
    {
        $config = ['text' => 'Be brief.', 'target' => 'system_prompt'];

        $response = app(AgentHookCreateTool::class)->handle(new Request($this->createArguments([
            'agent_id' => $this->agent->id,
            'config' => $config,
            'priority' => 0,
        ])));

        $this->assertFalse($response->isError(), (string) $response->content());
        $hook = AgentHook::sole();
        $this->assertSame($this->agent->id, $hook->agent_id);
        $this->assertSame(AgentHookPosition::PreExecute, $hook->position);
        $this->assertSame(AgentHookType::PromptInjection, $hook->type);
        $this->assertEquals($config, $hook->config);
        $this->assertSame(0, $hook->priority);
    }

    public function test_create_rejects_invalid_arguments(): void
    {
        $cases = [
            'name' => ['name' => str_repeat('a', 256)],
            'agent_id' => ['agent_id' => 'not-a-uuid'],
            'position' => ['position' => 'sometime'],
            'type' => ['type' => 'magic'],
            'config' => ['config' => ['a', 'b']],
            'priority' => ['priority' => 1000],
        ];

        foreach ($cases as $key => $override) {
            $this->assertValidationErrors(
                [$key],
                fn () => app(AgentHookCreateTool::class)->handle(new Request($this->createArguments($override))),
            );
        }

        $this->assertValidationErrors(
            ['name', 'position', 'type', 'config'],
            fn () => app(AgentHookCreateTool::class)->handle(new Request([])),
        );

        $this->assertSame(0, AgentHook::count());
    }

    public function test_create_refuses_an_agent_of_another_team(): void
    {
        $other = Agent::factory()->create();

        $response = app(AgentHookCreateTool::class)->handle(new Request($this->createArguments(['agent_id' => $other->id])));

        $this->assertTrue($response->isError());
        $this->assertStringContainsString('Agent not found', (string) $response->content());
        $this->assertSame(0, AgentHook::withoutGlobalScopes()->count());
    }

    public function test_team_wide_guardrail_created_through_the_tool_cancels_a_matching_run(): void
    {
        /** @var MockInterface&AiGatewayInterface $gateway */
        $gateway = Mockery::mock(AiGatewayInterface::class);
        $gateway->shouldNotReceive('complete');
        $gateway->shouldReceive('estimateCost')->andReturn(0);
        $this->app->instance(AiGatewayInterface::class, $gateway);

        app(AgentHookCreateTool::class)->handle(new Request($this->createArguments([
            'type' => 'guardrail',
            'config' => ['rules' => [
                ['field' => 'input', 'operator' => 'contains', 'value' => 'forbidden', 'message' => 'Blocked by test rule'],
            ]],
        ])));

        $result = app(ExecuteAgentAction::class)->execute(
            agent: $this->agent,
            input: ['task' => 'a forbidden task'],
            teamId: $this->team->id,
            userId: $this->user->id,
        );

        $this->assertNull($result['output']);
        $this->assertSame('failed', $result['execution']->status);
        $this->assertSame('Blocked by test rule', $result['execution']->error_message);
    }

    public function test_list_returns_agent_and_team_hooks(): void
    {
        $own = $this->makeHook(['agent_id' => $this->agent->id, 'name' => 'Own']);
        $teamWide = $this->makeHook(['name' => 'Team wide', 'priority' => 200]);
        $this->makeHook(['agent_id' => Agent::factory()->create(['team_id' => $this->team->id])->id]);

        $response = app(AgentHookListTool::class)->handle(new Request(['agent_id' => $this->agent->id]));

        $this->assertFalse($response->isError(), (string) $response->content());
        $hooks = json_decode((string) $response->content(), true);
        $this->assertSame([$own->id, $teamWide->id], array_column($hooks, 'id'));
        $this->assertSame(['agent', 'team'], array_column($hooks, 'scope'));
        $this->assertSame(
            ['id', 'name', 'position', 'type', 'config', 'priority', 'enabled', 'scope'],
            array_keys($hooks[0]),
        );
    }

    public function test_list_validates_agent_id_and_refuses_another_team(): void
    {
        foreach ([[], ['agent_id' => 'nope']] as $arguments) {
            $this->assertValidationErrors(
                ['agent_id'],
                fn () => app(AgentHookListTool::class)->handle(new Request($arguments)),
            );
        }

        $response = app(AgentHookListTool::class)->handle(new Request(['agent_id' => Agent::factory()->create()->id]));

        $this->assertTrue($response->isError());
        $this->assertStringContainsString('Agent not found', (string) $response->content());
    }

    public function test_toggle_and_delete_change_a_hook_of_the_team(): void
    {
        $hook = $this->makeHook();

        $response = app(AgentHookToggleTool::class)->handle(new Request(['hook_id' => $hook->id, 'enabled' => false]));
        $this->assertFalse($response->isError(), (string) $response->content());
        $this->assertFalse($hook->refresh()->enabled);

        app(AgentHookToggleTool::class)->handle(new Request(['hook_id' => $hook->id, 'enabled' => true]));
        $this->assertTrue($hook->refresh()->enabled);

        $response = app(AgentHookDeleteTool::class)->handle(new Request(['hook_id' => $hook->id]));
        $this->assertFalse($response->isError(), (string) $response->content());
        $this->assertSame(0, AgentHook::count());
    }

    public function test_toggle_and_delete_validate_arguments(): void
    {
        $this->assertValidationErrors(
            ['hook_id', 'enabled'],
            fn () => app(AgentHookToggleTool::class)->handle(new Request(['hook_id' => 'nope'])),
        );
        $this->assertValidationErrors(
            ['hook_id'],
            fn () => app(AgentHookDeleteTool::class)->handle(new Request(['hook_id' => 'nope'])),
        );
    }

    public function test_toggle_and_delete_do_not_find_a_hook_of_another_team(): void
    {
        $hook = $this->makeHook(['team_id' => Team::factory()->create()->id]);

        $responses = [
            app(AgentHookToggleTool::class)->handle(new Request(['hook_id' => $hook->id, 'enabled' => false])),
            app(AgentHookDeleteTool::class)->handle(new Request(['hook_id' => $hook->id])),
        ];

        foreach ($responses as $response) {
            $this->assertTrue($response->isError());
            $this->assertStringContainsString('Hook not found', (string) $response->content());
        }
        $this->assertTrue(AgentHook::withoutGlobalScopes()->findOrFail($hook->id)->enabled);
    }

    public function test_all_hook_tools_refuse_a_caller_without_a_team(): void
    {
        app()->offsetUnset('mcp.team_id');
        $this->user->update(['current_team_id' => null]);

        foreach ([AgentHookCreateTool::class, AgentHookListTool::class, AgentHookToggleTool::class, AgentHookDeleteTool::class] as $tool) {
            $response = app($tool)->handle(new Request([]));

            $this->assertInstanceOf(Response::class, $response);
            $this->assertTrue($response->isError());
            $this->assertStringContainsString('No current team.', (string) $response->content());
        }
    }

    /**
     * @param  array<string, mixed>  $override
     * @return array<string, mixed>
     */
    private function createArguments(array $override = []): array
    {
        return $override + [
            'name' => 'Hook',
            'position' => 'pre_execute',
            'type' => 'prompt_injection',
            'config' => [],
        ];
    }

    /**
     * @param  array<model-property<AgentHook>, mixed>  $attributes
     */
    private function makeHook(array $attributes = []): AgentHook
    {
        return AgentHook::create($attributes + [
            'team_id' => $this->team->id,
            'agent_id' => null,
            'name' => 'Hook',
            'position' => AgentHookPosition::PreExecute,
            'type' => AgentHookType::Guardrail,
            'config' => ['rules' => []],
            'priority' => 100,
            'enabled' => true,
        ]);
    }

    /**
     * @param  list<string>  $keys
     */
    private function assertValidationErrors(array $keys, callable $call): void
    {
        try {
            $call();
            $this->fail('Expected a validation error for '.implode(', ', $keys));
        } catch (ValidationException $e) {
            $this->assertSame($keys, array_keys($e->errors()));
        }
    }
}

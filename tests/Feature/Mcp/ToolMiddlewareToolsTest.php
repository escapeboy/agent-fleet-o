<?php

declare(strict_types=1);

namespace Tests\Feature\Mcp;

use App\Domain\Shared\Models\Team;
use App\Domain\Tool\Middleware\ToolRateLimit;
use App\Domain\Tool\Models\Tool;
use App\Domain\Tool\Models\ToolMiddlewareConfig;
use App\Mcp\Tools\Tool\ToolMiddlewareConfigTool;
use App\Mcp\Tools\Tool\ToolMiddlewareListTool;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Laravel\Mcp\Request;
use Tests\TestCase;

class ToolMiddlewareToolsTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private Team $team;

    private Tool $tool;

    protected function setUp(): void
    {
        parent::setUp();

        $this->user = User::factory()->create();
        $this->team = Team::factory()->create(['owner_id' => $this->user->id]);
        $this->user->update(['current_team_id' => $this->team->id]);
        $this->actingAs($this->user);
        app()->instance('mcp.team_id', $this->team->id);

        $this->tool = Tool::factory()->create(['team_id' => $this->team->id]);
    }

    public function test_config_stores_the_middleware_with_defaults(): void
    {
        $response = app(ToolMiddlewareConfigTool::class)->handle(new Request($this->configArguments([
            'config' => ['rate_limit' => 5],
        ])));

        $this->assertFalse($response->isError(), (string) $response->content());
        $row = ToolMiddlewareConfig::sole();
        $this->assertSame($this->tool->id, $row->tool_id);
        $this->assertSame(ToolRateLimit::class, $row->middleware_class);
        $this->assertSame('Limit', $row->label);
        $this->assertSame(['rate_limit' => 5], $row->config);
        $this->assertSame(100, $row->priority);
        $this->assertTrue($row->enabled);
    }

    public function test_second_call_updates_the_row_and_keeps_values_that_were_not_sent(): void
    {
        app(ToolMiddlewareConfigTool::class)->handle(new Request($this->configArguments([
            'config' => ['rate_limit' => 5],
            'priority' => 10,
            'enabled' => false,
        ])));
        $id = ToolMiddlewareConfig::sole()->id;

        foreach ([[], ['config' => null, 'priority' => null, 'enabled' => null]] as $extra) {
            $response = app(ToolMiddlewareConfigTool::class)->handle(new Request($this->configArguments([
                'middleware_class' => '\\'.ToolRateLimit::class,
                'label' => 'Renamed',
            ] + $extra)));

            $this->assertFalse($response->isError(), (string) $response->content());
            $row = ToolMiddlewareConfig::sole();
            $this->assertSame($id, $row->id);
            $this->assertSame(ToolRateLimit::class, $row->middleware_class);
            $this->assertSame('Renamed', $row->label);
            $this->assertSame(['rate_limit' => 5], $row->config);
            $this->assertSame(10, $row->priority);
            $this->assertFalse($row->enabled);
        }

        app(ToolMiddlewareConfigTool::class)->handle(new Request($this->configArguments([
            'config' => [],
            'priority' => 0,
            'enabled' => true,
        ])));

        $row = ToolMiddlewareConfig::sole();
        $this->assertSame([], $row->config);
        $this->assertSame(0, $row->priority);
        $this->assertTrue($row->enabled);
    }

    public function test_config_rejects_a_class_that_is_not_a_tool_middleware(): void
    {
        foreach ([Tool::class, 'App\\Missing\\Middleware'] as $class) {
            $response = app(ToolMiddlewareConfigTool::class)->handle(new Request($this->configArguments([
                'middleware_class' => $class,
            ])));

            $this->assertTrue($response->isError());
            $this->assertStringContainsString('INVALID_ARGUMENT', (string) $response->content());
        }

        $this->assertSame(0, ToolMiddlewareConfig::count());
    }

    public function test_config_rejects_invalid_arguments(): void
    {
        $cases = [
            'tool_id' => ['tool_id' => 'nope'],
            'middleware_class' => ['middleware_class' => 'not a class'],
            'label' => ['label' => str_repeat('a', 256)],
            'config' => ['config' => [1, 2]],
            'priority' => ['priority' => -1],
            'enabled' => ['enabled' => 'maybe'],
        ];

        foreach ($cases as $key => $override) {
            $this->assertValidationErrors(
                [$key],
                fn () => app(ToolMiddlewareConfigTool::class)->handle(new Request($this->configArguments($override))),
            );
        }

        $this->assertSame(0, ToolMiddlewareConfig::count());
    }

    public function test_config_refuses_platform_and_other_team_tools(): void
    {
        $tools = [
            Tool::factory()->create(['team_id' => null]),
            Tool::factory()->create(),
        ];

        foreach ($tools as $tool) {
            $response = app(ToolMiddlewareConfigTool::class)->handle(new Request($this->configArguments([
                'tool_id' => $tool->id,
            ])));

            $this->assertTrue($response->isError());
            $this->assertStringContainsString('Tool not found', (string) $response->content());
        }

        $this->assertSame(0, ToolMiddlewareConfig::count());
    }

    public function test_list_reads_team_and_platform_tools(): void
    {
        foreach ([$this->tool, Tool::factory()->create(['team_id' => null])] as $tool) {
            ToolMiddlewareConfig::create([
                'tool_id' => $tool->id,
                'middleware_class' => ToolRateLimit::class,
                'label' => 'Limit',
                'config' => [],
                'priority' => 100,
                'enabled' => true,
            ]);

            $response = app(ToolMiddlewareListTool::class)->handle(new Request(['tool_id' => $tool->id]));

            $this->assertFalse($response->isError(), (string) $response->content());
            $payload = json_decode((string) $response->content(), true);
            $this->assertSame(['built_in', 'custom'], array_keys($payload));
            $this->assertSame([ToolRateLimit::class], array_column($payload['custom'], 'middleware_class'));
        }
    }

    public function test_list_validates_tool_id_and_refuses_another_team(): void
    {
        $this->assertValidationErrors(
            ['tool_id'],
            fn () => app(ToolMiddlewareListTool::class)->handle(new Request(['tool_id' => 'nope'])),
        );

        $response = app(ToolMiddlewareListTool::class)->handle(new Request(['tool_id' => Tool::factory()->create()->id]));

        $this->assertTrue($response->isError());
        $this->assertStringContainsString('Tool not found', (string) $response->content());
    }

    public function test_both_tools_refuse_a_caller_without_a_team(): void
    {
        app()->offsetUnset('mcp.team_id');
        $this->user->update(['current_team_id' => null]);

        foreach ([ToolMiddlewareConfigTool::class, ToolMiddlewareListTool::class] as $tool) {
            $response = app($tool)->handle(new Request([]));

            $this->assertTrue($response->isError());
            $this->assertStringContainsString('No current team.', (string) $response->content());
        }
    }

    /**
     * @param  array<string, mixed>  $override
     * @return array<string, mixed>
     */
    private function configArguments(array $override = []): array
    {
        return $override + [
            'tool_id' => $this->tool->id,
            'middleware_class' => ToolRateLimit::class,
            'label' => 'Limit',
        ];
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

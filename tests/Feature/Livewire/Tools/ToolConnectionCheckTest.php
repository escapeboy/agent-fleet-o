<?php

namespace Tests\Feature\Livewire\Tools;

use App\Domain\Shared\Models\Team;
use App\Domain\Tool\Enums\ToolType;
use App\Domain\Tool\Models\Tool;
use App\Domain\Tool\Services\McpHttpClient;
use App\Livewire\Tools\ToolDetailPage;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Mockery;
use Mockery\MockInterface;
use Tests\TestCase;

class ToolConnectionCheckTest extends TestCase
{
    use RefreshDatabase;

    private Team $team;

    private function actAsRole(string $role): void
    {
        $user = User::factory()->create();
        $this->team = Team::factory()->create();
        $user->update(['current_team_id' => $this->team->id]);
        $this->team->users()->attach($user, ['role' => $role]);
        $this->actingAs($user);
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function makeTool(array $attributes = []): Tool
    {
        return Tool::factory()->create($attributes + [
            'team_id' => $this->team->id,
            'type' => ToolType::McpHttp,
            'transport_config' => ['url' => 'https://mcp.example.com/mcp'],
        ]);
    }

    private function mockClient(): MockInterface
    {
        $mock = Mockery::mock(McpHttpClient::class);
        $this->app->instance(McpHttpClient::class, $mock);

        return $mock;
    }

    public function test_member_checks_the_connection_and_sees_the_outcome(): void
    {
        $this->actAsRole('member');
        $tool = $this->makeTool();
        $this->mockClient()->shouldReceive('listTools')->twice()->andReturnUsing(
            fn () => throw new \RuntimeException('Connection refused by server'),
            fn () => [],
        );

        Livewire::test(ToolDetailPage::class, ['tool' => $tool])
            ->assertSee('Check connection')
            ->assertSee('Not checked')
            ->call('checkConnection')
            ->assertSee('Unreachable')
            ->assertSee('Connection refused by server')
            ->call('checkConnection')
            ->assertSee('Healthy')
            ->assertSee('Connection successful.')
            ->assertDontSee('Connection refused by server');
    }

    public function test_an_old_reason_is_not_shown_beside_another_status(): void
    {
        $this->actAsRole('member');
        $tool = $this->makeTool(['health_status' => 'error', 'health_error' => 'stale failure reason']);

        Livewire::test(ToolDetailPage::class, ['tool' => $tool])
            ->assertSee('Check failed')
            ->assertDontSee('stale failure reason');
    }

    public function test_checks_are_rate_limited(): void
    {
        $this->actAsRole('member');
        $tool = $this->makeTool();
        $this->mockClient()->shouldReceive('listTools')->times(5)->andReturn([]);

        $component = Livewire::test(ToolDetailPage::class, ['tool' => $tool]);
        for ($i = 0; $i < 6; $i++) {
            $component->call('checkConnection');
        }

        $component->assertSee('Too many connection checks');
    }

    public function test_viewer_has_no_button_and_cannot_check(): void
    {
        $this->actAsRole('viewer');
        $tool = $this->makeTool();
        $this->mockClient()->shouldNotReceive('listTools');

        Livewire::test(ToolDetailPage::class, ['tool' => $tool])
            ->assertDontSee('Check connection')
            ->call('checkConnection')
            ->assertForbidden();
    }

    public function test_platform_and_non_http_tools_cannot_be_checked(): void
    {
        $this->actAsRole('member');
        $platform = $this->makeTool(['team_id' => null, 'is_platform' => true]);
        $stdio = $this->makeTool(['type' => ToolType::McpStdio, 'transport_config' => ['command' => 'echo']]);
        $this->mockClient()->shouldNotReceive('listTools');

        foreach ([$platform, $stdio] as $tool) {
            Livewire::test(ToolDetailPage::class, ['tool' => $tool])
                ->assertDontSee('Check connection')
                ->call('checkConnection')
                ->assertOk();

            $this->assertNull($tool->refresh()->health_status);
        }
    }
}

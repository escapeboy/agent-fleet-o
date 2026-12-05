<?php

namespace Tests\Feature\Livewire\Settings;

use App\Infrastructure\AI\Services\ClaudeCodeUsageMeter;
use App\Infrastructure\AI\Services\LocalAgentDiscovery;
use App\Livewire\Settings\GlobalSettingsPage;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Livewire\Livewire;
use Mockery;
use Mockery\MockInterface;
use Tests\Feature\Api\V1\ApiTestCase;

class GlobalSettingsLocalAgentUsageTest extends ApiTestCase
{
    private CarbonImmutable $now;

    protected function setUp(): void
    {
        parent::setUp();

        config(['app.deployment_mode' => 'self_hosted', 'cloud.mode' => false]);
        config(['local_agents.enabled' => true]);
        Cache::flush();

        $this->now = CarbonImmutable::parse('2026-01-01 00:00:00', 'UTC');
        CarbonImmutable::setTestNow($this->now);

        /** @var LocalAgentDiscovery&MockInterface $discovery */
        $discovery = Mockery::mock(LocalAgentDiscovery::class);
        $agents = ['claude-code' => ['name' => 'Claude Code', 'description' => 'Anthropic coding agent']];
        $discovery->shouldReceive('allAgents')->andReturn($agents);
        $discovery->shouldReceive('detect')->andReturn(['claude-code' => ['name' => 'Claude Code', 'version' => '2.0.0']]);
        $discovery->shouldReceive('isBridgeMode')->andReturn(false);
        $discovery->shouldReceive('isRelayMode')->andReturn(false);
        $discovery->shouldReceive('needsBridgeConfig')->andReturn(false);
        $discovery->shouldReceive('bridgeHealth')->andReturn(false);
        $this->app->instance(LocalAgentDiscovery::class, $discovery);

        $this->actingAs($this->user);
    }

    protected function tearDown(): void
    {
        CarbonImmutable::setTestNow();
        Mockery::close();
        parent::tearDown();
    }

    public function test_agents_tab_shows_usage_windows(): void
    {
        app(ClaudeCodeUsageMeter::class)->record('claude-code', [
            ['rate_limit_type' => 'five_hour', 'status' => 'allowed_warning', 'resets_at' => $this->now->addHours(2)->getTimestamp(), 'utilization' => 0.81],
            ['rate_limit_type' => 'seven_day', 'status' => 'allowed', 'resets_at' => $this->now->addDays(3)->getTimestamp(), 'utilization' => null],
        ], $this->now);

        Livewire::test(GlobalSettingsPage::class)
            ->set('activeTab', 'agents')
            ->assertSee('Claude Code')
            ->assertSee('5-hour')
            ->assertSee('81%')
            ->assertSee('allowed_warning')
            ->assertSee('Weekly')
            ->assertSee('resets 2 hours from now')
            ->assertSee('2026-01-01 02:00 UTC');
    }

    public function test_agents_tab_without_usage_shows_no_usage_lines(): void
    {
        Livewire::test(GlobalSettingsPage::class)
            ->set('activeTab', 'agents')
            ->assertSee('Claude Code')
            ->assertDontSee('5-hour')
            ->assertDontSee('resets ');
    }
}

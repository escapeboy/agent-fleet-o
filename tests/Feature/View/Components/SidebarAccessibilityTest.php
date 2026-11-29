<?php

declare(strict_types=1);

namespace Tests\Feature\View\Components;

use App\Domain\Approval\Enums\ApprovalStatus;
use App\Domain\Approval\Models\ApprovalRequest;
use App\Domain\Shared\Models\Team;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class SidebarAccessibilityTest extends TestCase
{
    use RefreshDatabase;

    private const GROUPS = ['fleet', 'build', 'monitor', 'marketplace', 'settings'];

    private Team $team;

    protected function setUp(): void
    {
        parent::setUp();

        $user = User::factory()->create();
        $this->team = Team::create([
            'name' => 'Sidebar Test',
            'slug' => 'sidebar-test',
            'owner_id' => $user->id,
            'settings' => [],
        ]);
        $user->update(['current_team_id' => $this->team->id]);
        $this->team->users()->attach($user, ['role' => 'owner']);
        $this->actingAs($user);
    }

    private function renderBaseSidebar(): string
    {
        return view()->file(dirname(__DIR__, 4).'/resources/views/components/sidebar.blade.php')->render();
    }

    public function test_rail_buttons_control_their_flyout_panels(): void
    {
        $html = $this->renderBaseSidebar();

        foreach (self::GROUPS as $group) {
            $this->assertStringContainsString('aria-controls="sidebar-panel-'.$group.'"', $html);
            $this->assertStringContainsString(':aria-expanded="nav === \''.$group.'\'"', $html);
            $this->assertStringContainsString('id="sidebar-panel-'.$group.'"', $html);
        }
    }

    public function test_pending_dots_have_screen_reader_text(): void
    {
        ApprovalRequest::create([
            'team_id' => $this->team->id,
            'status' => ApprovalStatus::Pending,
            'context' => ['summary' => 'Pending one'],
        ]);

        $html = $this->renderBaseSidebar();

        // Fleet rail, Monitor rail, mobile Fleet, mobile Monitor.
        $this->assertSame(4, substr_count($html, '<span class="sr-only">1 pending approval</span>'));
        $this->assertSame(4, preg_match_all('/<span class="absolute[^"]*rounded-full bg-red-500[^"]*" aria-hidden="true"><\/span>/', $html));
    }

    public function test_no_pending_text_without_pending_approvals(): void
    {
        $html = $this->renderBaseSidebar();

        $this->assertStringNotContainsString('pending approval', $html);
    }

    public function test_agent_sessions_link_has_clock_icon(): void
    {
        $html = $this->renderBaseSidebar();

        $this->assertMatchesRegularExpression('/fa-clock[^>]*><\/i>\s*Agent Sessions/', $html);
    }
}

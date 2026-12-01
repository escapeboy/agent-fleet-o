<?php

declare(strict_types=1);

namespace Tests\Feature\View;

use App\Domain\Shared\Models\Team;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AppLayoutAccessibilityTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
    }

    private function actAsTeamUser(): void
    {
        $user = User::factory()->create();
        $team = Team::create(['name' => 'T', 'slug' => 't', 'owner_id' => $user->id, 'settings' => []]);
        $user->update(['current_team_id' => $team->id]);
        $team->users()->attach($user, ['role' => 'owner']);
        $this->actingAs($user);
    }

    private function renderDashboard(): string
    {
        $this->actAsTeamUser();

        return (string) $this->get(route('dashboard'))->assertOk()->getContent();
    }

    public function test_app_layout_renders_skip_link_to_main_content(): void
    {
        $html = $this->renderDashboard();

        $this->assertMatchesRegularExpression('/<a href="#main-content"[^>]*>\s*Skip to main content\s*<\/a>/', $html);
        $this->assertMatchesRegularExpression('/<main[^>]*\sid="main-content"/', $html);
    }

    public function test_skip_link_comes_before_navigation(): void
    {
        $html = $this->renderDashboard();

        $link = strpos($html, 'href="#main-content"');
        $this->assertNotFalse($link);

        foreach (['<nav', '<aside', '<header', '<main'] as $tag) {
            $pos = strpos($html, $tag);
            if ($pos !== false) {
                $this->assertLessThan($pos, $link, "Skip link must come before the first {$tag}");
            }
        }
        $this->assertNotFalse(strpos($html, '<main'));
    }

    public function test_app_shell_uses_dynamic_viewport_height(): void
    {
        $html = $this->renderDashboard();

        $this->assertStringContainsString('flex h-dvh overflow-hidden', $html);
        $this->assertStringNotContainsString('h-screen overflow-hidden', $html);
    }
}

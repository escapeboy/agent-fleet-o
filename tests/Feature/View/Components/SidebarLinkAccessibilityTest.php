<?php

declare(strict_types=1);

namespace Tests\Feature\View\Components;

use Illuminate\Support\Facades\Blade;
use Tests\TestCase;

class SidebarLinkAccessibilityTest extends TestCase
{
    public function test_active_link_has_aria_current_page(): void
    {
        $html = Blade::render('<x-sidebar-link href="/x" :active="true">A</x-sidebar-link>');

        $this->assertStringContainsString('aria-current="page"', $html);
    }

    public function test_inactive_link_has_no_aria_current(): void
    {
        $html = Blade::render('<x-sidebar-link href="/x" :active="false">A</x-sidebar-link>');

        $this->assertStringNotContainsString('aria-current', $html);
    }

    public function test_clock_icon_renders_font_awesome_clock(): void
    {
        $html = Blade::render('<x-sidebar-link href="/x" icon="clock">A</x-sidebar-link>');

        $this->assertMatchesRegularExpression('/<i class="[^"]*\bfa-clock\b[^"]*"/', $html);
    }

    public function test_icon_is_hidden_from_assistive_technology(): void
    {
        $html = Blade::render('<x-sidebar-link href="/x" icon="bolt">A</x-sidebar-link>');

        $this->assertMatchesRegularExpression('/<i class="[^"]*fa-bolt[^"]*" aria-hidden="true"><\/i>/', $html);
    }

    public function test_unknown_or_missing_icon_renders_no_icon_element(): void
    {
        $this->assertStringNotContainsString('<i ', Blade::render('<x-sidebar-link href="/x" icon="not-an-icon">A</x-sidebar-link>'));
        $this->assertStringNotContainsString('<i ', Blade::render('<x-sidebar-link href="/x">A</x-sidebar-link>'));
    }
}

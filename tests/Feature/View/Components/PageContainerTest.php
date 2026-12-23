<?php

namespace Tests\Feature\View\Components;

use Illuminate\Support\Facades\Blade;
use Tests\TestCase;

class PageContainerTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
    }

    public function test_renders_a_div_with_the_shared_width_and_side_padding(): void
    {
        $html = Blade::render('<x-page-container>Body</x-page-container>');

        $this->assertMatchesRegularExpression('/^\s*<div\s[^>]*data-page-container[^>]*>\s*Body\s*<\/div>\s*$/', $html);
        $this->assertStringContainsString('class="mx-auto max-w-7xl px-6 lg:px-8"', $html);
    }

    public function test_appends_caller_classes_and_passes_other_attributes_through(): void
    {
        $html = Blade::render('<x-page-container class="py-12" x-data="{ q: \'\' }">Body</x-page-container>');

        $this->assertStringContainsString('class="mx-auto max-w-7xl px-6 lg:px-8 py-12"', $html);
        $this->assertStringContainsString('x-data="{ q: \'\' }"', $html);
    }

    public function test_renders_the_requested_tag(): void
    {
        $html = Blade::render('<x-page-container as="article">Body</x-page-container>');

        $this->assertMatchesRegularExpression('/^\s*<article\s[^>]*data-page-container[^>]*>\s*Body\s*<\/article>\s*$/', $html);
    }

    public function test_menu_logo_row_uses_the_container(): void
    {
        $html = Blade::render('<x-landing.nav />');

        $this->assertMatchesRegularExpression(
            '/<div\s[^>]*data-page-container[^>]*>\s*(?:<!--.*?-->\s*)?<a href="[^"]*" class="flex items-center gap-2\.5">/s',
            $html,
        );
    }
}

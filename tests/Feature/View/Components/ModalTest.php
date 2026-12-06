<?php

namespace Tests\Feature\View\Components;

use Illuminate\Support\Facades\Blade;
use Tests\TestCase;

class ModalTest extends TestCase
{
    private function renderModal(string $attributes = ''): string
    {
        return Blade::render(
            '<x-modal id="t" title="Hello" on-close="$wire.set(\'open\', false)" '.$attributes.'>body</x-modal>',
        );
    }

    public function test_renders_dialog_role_and_label_tied_to_heading(): void
    {
        $html = $this->renderModal();

        $this->assertStringContainsString('role="dialog"', $html);
        $this->assertStringContainsString('aria-modal="true"', $html);
        $this->assertStringContainsString('aria-labelledby="t-title"', $html);
        $this->assertMatchesRegularExpression('/<h2[^>]*id="t-title"[^>]*>\s*Hello\s*<\/h2>/', $html);
        $this->assertStringContainsString('body', $html);
    }

    public function test_traps_focus_and_closes_on_escape_and_click_outside(): void
    {
        $html = $this->renderModal();

        $this->assertStringContainsString('x-trap', $html);
        $this->assertStringContainsString('x-on:keydown.escape.window="$wire.set(&#039;open&#039;, false)"', $html);
        $this->assertStringContainsString('x-on:click.outside="$wire.set(&#039;open&#039;, false)"', $html);
    }

    public function test_close_button_has_accessible_label(): void
    {
        $html = $this->renderModal();

        $this->assertMatchesRegularExpression('/<button[^>]*type="button"[^>]*aria-label="Close"/', $html);
        $this->assertStringContainsString('aria-hidden="true"', $html);
    }

    public function test_max_width_whitelist(): void
    {
        $this->assertStringContainsString('max-w-md', $this->renderModal());
        $this->assertStringContainsString('max-w-lg', $this->renderModal('max-width="lg"'));
        $this->assertStringContainsString('max-w-md', $this->renderModal('max-width="bogus"'));
    }

    public function test_title_is_escaped(): void
    {
        $html = Blade::render(
            '<x-modal id="t" :title="$title" on-close="close()">x</x-modal>',
            ['title' => '<script>alert(1)</script>'],
        );

        $this->assertStringNotContainsString('<script>alert(1)</script>', $html);
        $this->assertStringContainsString('&lt;script&gt;', $html);
    }
}

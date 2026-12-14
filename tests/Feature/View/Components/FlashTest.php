<?php

namespace Tests\Feature\View\Components;

use Illuminate\Support\Facades\Blade;
use Tests\TestCase;

class FlashTest extends TestCase
{
    public function test_renders_nothing_when_nothing_flashed(): void
    {
        $html = Blade::render('<x-flash />');

        $this->assertStringNotContainsString('role="status"', $html);
        $this->assertStringNotContainsString('role="alert"', $html);
    }

    public function test_message_and_success_render_as_status(): void
    {
        session()->flash('message', 'Saved it');
        $html = Blade::render('<x-flash />');
        $this->assertStringContainsString('role="status"', $html);
        $this->assertStringContainsString('Saved it', $html);
        $this->assertStringNotContainsString('role="alert"', $html);

        session()->flush();
        session()->flash('success', 'Worked');
        $html = Blade::render('<x-flash />');
        $this->assertStringContainsString('role="status"', $html);
        $this->assertStringContainsString('Worked', $html);
    }

    public function test_error_renders_as_alert_and_is_never_auto_removed(): void
    {
        session()->flash('error', 'Boom <b>bad</b>');
        $html = Blade::render('<x-flash class="mb-4" />');

        $this->assertStringContainsString('role="alert"', $html);
        $this->assertStringContainsString('Boom &lt;b&gt;bad&lt;/b&gt;', $html);
        $this->assertStringContainsString('mb-4', $html);
        $this->assertStringContainsString('aria-label="Dismiss"', $html);
        $this->assertStringNotContainsString('setTimeout', $html);
        $this->assertStringNotContainsString('remove()', $html);
    }
}

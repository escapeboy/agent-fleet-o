<?php

declare(strict_types=1);

namespace Tests\Feature\View\Components;

use Illuminate\Support\Facades\Blade;
use Tests\TestCase;

class FormFieldAccessibilityTest extends TestCase
{
    public function test_input_without_id_gets_id_from_wire_model_and_label_for_matches(): void
    {
        $html = Blade::render('<x-form-input label="Name" wire:model="name" />');

        $for = $this->labelFor($html);
        $this->assertStringContainsString('name', $for);
        $this->assertSame($for, $this->controlId($html, 'input'));
    }

    public function test_explicit_id_is_kept(): void
    {
        $html = Blade::render('<x-form-input id="custom" label="L" wire:model="name" />');

        $this->assertSame('custom', $this->labelFor($html));
        $this->assertSame(1, substr_count($html, 'id="custom"'));
        $this->assertStringNotContainsString('field-', $html);
    }

    public function test_dotted_wire_model_produces_valid_id(): void
    {
        $html = Blade::render('<x-form-input label="Step" wire:model.live="steps.0.name" />');

        $id = $this->controlId($html, 'input');
        $this->assertMatchesRegularExpression('/^[A-Za-z][A-Za-z0-9_-]*$/', $id);
        $this->assertSame($id, $this->labelFor($html));
    }

    public function test_input_error_sets_aria_invalid_and_describedby(): void
    {
        $html = Blade::render('<x-form-input label="Name" wire:model="name" error="Required" />');

        $this->assertMatchesRegularExpression('/<input[^>]*aria-invalid="true"/', $html);
        $errorId = $this->paragraphId($html, 'Required');
        $this->assertContains($errorId, $this->describedBy($html, 'input'));
    }

    public function test_no_error_means_no_aria_invalid(): void
    {
        $html = Blade::render('<x-form-input label="Name" wire:model="name" hint="H" />');

        $this->assertStringNotContainsString('aria-invalid', $html);
        $this->assertSame([$this->paragraphId($html, 'H')], $this->describedBy($html, 'input'));
    }

    public function test_select_renders_hint_and_not_as_attribute(): void
    {
        $html = Blade::render('<x-form-select label="Reset" wire:model="period" hint="When the budget cap resets"><option>a</option></x-form-select>');

        $hintId = $this->paragraphId($html, 'When the budget cap resets');
        $this->assertContains($hintId, $this->describedBy($html, 'select'));
        $this->assertDoesNotMatchRegularExpression('/<select[^>]*\shint=/', $html);
    }

    public function test_select_label_for_and_error_aria(): void
    {
        $html = Blade::render('<x-form-select label="Reset" wire:model="period" error="Pick one"><option>a</option></x-form-select>');

        $id = $this->controlId($html, 'select');
        $this->assertNotSame('', $id);
        $this->assertSame($id, $this->labelFor($html));
        $this->assertMatchesRegularExpression('/<select[^>]*aria-invalid="true"/', $html);
        $this->assertContains($this->paragraphId($html, 'Pick one'), $this->describedBy($html, 'select'));
    }

    public function test_textarea_label_for_hint_and_error_aria(): void
    {
        $html = Blade::render('<x-form-textarea label="Notes" wire:model="notes" hint="Optional" error="Too long" />');

        $id = $this->controlId($html, 'textarea');
        $this->assertSame($id, $this->labelFor($html));
        $this->assertMatchesRegularExpression('/<textarea[^>]*aria-invalid="true"/', $html);
        $describedBy = $this->describedBy($html, 'textarea');
        $this->assertContains($this->paragraphId($html, 'Optional'), $describedBy);
        $this->assertContains($this->paragraphId($html, 'Too long'), $describedBy);
    }

    public function test_without_wire_model_falls_back_to_name_then_unique(): void
    {
        $html = Blade::render('<x-form-input label="Email" name="email" />');
        $id = $this->controlId($html, 'input');
        $this->assertStringContainsString('email', $id);
        $this->assertSame($id, $this->labelFor($html));

        $html = Blade::render('<x-form-input label="Anon" />');
        $id = $this->controlId($html, 'input');
        $this->assertNotSame('', $id);
        $this->assertSame($id, $this->labelFor($html));
    }

    private function labelFor(string $html): string
    {
        $this->assertMatchesRegularExpression('/<label[^>]*\sfor="([^"]+)"/', $html);
        preg_match('/<label[^>]*\sfor="([^"]+)"/', $html, $m);

        return $m[1];
    }

    private function controlId(string $html, string $tag): string
    {
        $this->assertMatchesRegularExpression('/<'.$tag.'[^>]*\sid="([^"]+)"/', $html);
        preg_match('/<'.$tag.'[^>]*\sid="([^"]+)"/', $html, $m);

        return $m[1];
    }

    private function paragraphId(string $html, string $text): string
    {
        $pattern = '/<p[^>]*\sid="([^"]+)"[^>]*>\s*'.preg_quote($text, '/').'\s*<\/p>/';
        $this->assertMatchesRegularExpression($pattern, $html);
        preg_match($pattern, $html, $m);

        return $m[1];
    }

    /**
     * @return list<string>
     */
    private function describedBy(string $html, string $tag): array
    {
        $pattern = '/<'.$tag.'[^>]*\saria-describedby="([^"]+)"/';
        $this->assertMatchesRegularExpression($pattern, $html);
        preg_match($pattern, $html, $m);

        return array_values(array_filter(explode(' ', $m[1])));
    }
}

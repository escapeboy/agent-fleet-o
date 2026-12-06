<?php

declare(strict_types=1);

namespace Tests\Feature\View\Components;

use Illuminate\Support\Facades\Blade;
use Tests\TestCase;

class SortableThTest extends TestCase
{
    private function renderTh(string $field, string $sortField, string $direction, string $class = ''): string
    {
        $classAttr = $class !== '' ? ' class="'.$class.'"' : '';

        return Blade::render(
            '<x-sortable-th field="'.$field.'" sort-field="'.$sortField.'" sort-direction="'.$direction.'"'.$classAttr.'>Label</x-sortable-th>',
        );
    }

    public function test_renders_focusable_button_that_calls_sort_by(): void
    {
        $html = Blade::render('<x-sortable-th field="name" sort-field="created_at" sort-direction="desc">Name</x-sortable-th>');

        $this->assertMatchesRegularExpression('/<th\b[^>]*>\s*<button type="button"/', $html);
        $this->assertStringContainsString('wire:click="sortBy(\'name\')"', $html);
        $this->assertStringContainsString('Name', $html);
    }

    public function test_active_ascending_column_has_aria_sort_ascending(): void
    {
        $html = $this->renderTh('name', 'name', 'asc');

        $this->assertMatchesRegularExpression('/<th\b[^>]*aria-sort="ascending"/', $html);
        $this->assertMatchesRegularExpression('/<span class="sr-only">[^<]*sorted ascending<\/span>/', $html);
    }

    public function test_active_descending_column_has_aria_sort_descending(): void
    {
        $html = $this->renderTh('name', 'name', 'desc');

        $this->assertMatchesRegularExpression('/<th\b[^>]*aria-sort="descending"/', $html);
        $this->assertMatchesRegularExpression('/<span class="sr-only">[^<]*sorted descending<\/span>/', $html);
    }

    public function test_inactive_column_has_no_aria_sort(): void
    {
        $html = $this->renderTh('name', 'created_at', 'desc');

        $this->assertStringContainsString('<th', $html);
        $this->assertStringNotContainsString('aria-sort', $html);
        $this->assertStringNotContainsString('sorted', $html);
    }

    public function test_arrow_glyph_is_hidden_from_assistive_technology(): void
    {
        $active = $this->renderTh('name', 'name', 'desc');
        $inactive = $this->renderTh('name', 'status', 'asc');

        $this->assertMatchesRegularExpression('/<span aria-hidden="true"[^>]*>\s*&#9660;\s*<\/span>/', $active);
        $this->assertMatchesRegularExpression('/<span aria-hidden="true"[^>]*>\s*&#9650;\s*<\/span>/', $inactive);
    }

    public function test_passes_through_th_classes(): void
    {
        $html = $this->renderTh('name', 'name', 'asc', 'hidden md:table-cell px-6');

        $this->assertMatchesRegularExpression('/<th\b[^>]*class="[^"]*hidden md:table-cell px-6[^"]*"/', $html);
    }
}

<?php

declare(strict_types=1);

namespace Tests\Feature\View;

use App\Domain\Shared\Models\Team;
use App\Livewire\Assistant\AssistantPanel;
use App\Models\User;
use DOMDocument;
use DOMElement;
use DOMXPath;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Blade;
use Livewire\Livewire;
use Tests\TestCase;

class MobileBottomBarClearanceTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
    }

    private function element(string $html, string $query): DOMElement
    {
        $document = new DOMDocument;
        $previous = libxml_use_internal_errors(true);
        $document->loadHTML('<?xml encoding="UTF-8">'.$html);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        $nodes = (new DOMXPath($document))->query($query);
        $node = $nodes === false ? null : $nodes->item(0);
        $this->assertInstanceOf(DOMElement::class, $node, "No element matches {$query}");

        return $node;
    }

    /**
     * @return list<string>
     */
    private function classTokens(DOMElement $element): array
    {
        return preg_split('/\s+/', trim($element->getAttribute('class'))) ?: [];
    }

    private function assistantButton(): DOMElement
    {
        $user = User::factory()->create();
        $team = Team::factory()->create(['owner_id' => $user->id]);
        $user->update(['current_team_id' => $team->id]);
        $team->users()->attach($user, ['role' => 'owner']);
        $this->actingAs($user);

        return $this->element(
            Livewire::test(AssistantPanel::class)->html(),
            '//button[@title="Open Assistant (Cmd+K)"]',
        );
    }

    public function test_assistant_button_clears_the_bottom_bar(): void
    {
        $classes = $this->classTokens($this->assistantButton());

        $this->assertContains('bottom-20', $classes);
        $this->assertContains('lg:bottom-6', $classes);
        $this->assertNotContains('bottom-6', $classes);
    }

    public function test_assistant_button_has_an_accessible_name(): void
    {
        $button = $this->assistantButton();

        $this->assertSame('Open Assistant', $button->getAttribute('aria-label'));

        $icon = $button->getElementsByTagName('i')->item(0);
        $this->assertInstanceOf(DOMElement::class, $icon);
        $this->assertSame('true', $icon->getAttribute('aria-hidden'));
    }

    public function test_pwa_popups_clear_the_bottom_bar(): void
    {
        $popups = [
            '<x-pwa-install-prompt />' => '//div[@role="dialog"]',
            '<x-pwa-update-toast />' => '//div[@role="alert"]',
        ];

        foreach ($popups as $template => $query) {
            $classes = $this->classTokens($this->element(Blade::render($template), $query));

            $this->assertContains('bottom-20', $classes, $template);
            $this->assertContains('lg:bottom-4', $classes, $template);
            $this->assertNotContains('bottom-4', $classes, $template);
        }
    }

    public function test_app_layout_reserves_space_for_the_bottom_bar(): void
    {
        $layout = (string) file_get_contents(dirname(__DIR__, 3).'/resources/views/layouts/app.blade.php');

        $this->assertSame(1, preg_match('/\{\{-- Main Content --\}\}\s*<div class="([^"]*)"/', $layout, $matches));

        $classes = preg_split('/\s+/', trim($matches[1])) ?: [];
        $this->assertContains('pb-14', $classes);
        $this->assertContains('lg:pb-0', $classes);
    }
}

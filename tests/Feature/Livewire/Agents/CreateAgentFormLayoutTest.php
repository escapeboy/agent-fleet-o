<?php

namespace Tests\Feature\Livewire\Agents;

use App\Domain\GitRepository\Models\GitRepository;
use App\Domain\Shared\Models\Team;
use App\Domain\Skill\Models\Skill;
use App\Domain\Tool\Models\Tool;
use App\Livewire\Agents\CreateAgentForm;
use App\Models\User;
use DOMDocument;
use DOMElement;
use DOMXPath;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Livewire\Livewire;
use Tests\TestCase;

class CreateAgentFormLayoutTest extends TestCase
{
    use RefreshDatabase;

    private const PICKER_LABELS = ['Assign Skills', 'Assign Tools', 'Linked Git Repositories'];

    private const FILTERABLE_PICKER_LABELS = ['Assign Skills', 'Assign Tools'];

    private Team $team;

    protected function setUp(): void
    {
        parent::setUp();

        $user = User::factory()->create();

        $this->team = Team::create([
            'name' => 'Layout Team',
            'slug' => 'layout-team-'.uniqid(),
            'owner_id' => $user->id,
            'settings' => [],
        ]);
        $this->team->users()->attach($user->id, ['role' => 'owner']);

        $user->update(['current_team_id' => $this->team->id]);
        $this->actingAs($user);
    }

    public function test_field_grids_have_no_empty_columns(): void
    {
        if (Schema::hasColumn('agents', 'max_credits_per_call')) {
            Schema::table('agents', fn (Blueprint $table) => $table->dropColumn('max_credits_per_call'));
        }

        $html = Livewire::test(CreateAgentForm::class)->html();

        $this->assertStringNotContainsString('Max credits per call', $html);
        $this->assertFieldGridsAreFilled($html);
    }

    public function test_field_grids_have_no_empty_columns_with_max_credits_field(): void
    {
        if (! Schema::hasColumn('agents', 'max_credits_per_call')) {
            Schema::table('agents', fn (Blueprint $table) => $table->integer('max_credits_per_call')->nullable());
        }

        $html = Livewire::test(CreateAgentForm::class)->html();

        $this->assertStringContainsString('Max credits per call', $html);
        $this->assertFieldGridsAreFilled($html);

        $shared = $this->parse($html)->query(
            '//div[contains(concat(" ", normalize-space(@class), " "), " grid ")]'
            .'[.//select[@id="ownerUserId"]]'
            .'[.//input[@*[name()="wire:model.number"]="maxCreditsPerCall"]]',
        );

        $this->assertNotFalse($shared);
        $this->assertSame(1, $shared->length, 'Owner and Max credits per call share one grid');
    }

    public function test_skill_and_tool_pickers_choose_columns_by_visible_items(): void
    {
        foreach ([1, 2] as $count) {
            $this->createPickerItems($count);

            $xpath = $this->parse(Livewire::test(CreateAgentForm::class)->html());

            foreach (self::FILTERABLE_PICKER_LABELS as $label) {
                $grid = $this->pickerGrid($xpath, $label);

                $this->assertContains('grid-cols-1', $this->classes($grid), $label);
                $this->assertNotContains('sm:grid-cols-2', $this->classes($grid), $label);
                $this->assertSame("filtered.length > 1 ? 'sm:grid-cols-2' : ''", $grid->getAttribute(':class'), $label);
            }
        }
    }

    public function test_single_item_pickers_use_one_column(): void
    {
        $this->createPickerItems(1);

        $xpath = $this->parse(Livewire::test(CreateAgentForm::class)->html());

        foreach (self::PICKER_LABELS as $label) {
            $this->assertNotContains('sm:grid-cols-2', $this->pickerGridClasses($xpath, $label), $label);
        }
    }

    public function test_multi_item_pickers_keep_two_columns(): void
    {
        $this->createPickerItems(2);

        $xpath = $this->parse(Livewire::test(CreateAgentForm::class)->html());

        // Skill and tool columns follow the search filter, so they are bound in the browser.
        $this->assertContains('sm:grid-cols-2', $this->pickerGridClasses($xpath, 'Linked Git Repositories'));
    }

    public function test_form_stays_single_column_on_narrow_screens(): void
    {
        $this->createPickerItems(2);

        $xpath = $this->parse(Livewire::test(CreateAgentForm::class)->html());

        $grids = 0;

        foreach ($this->elementsWithClassAttribute($xpath) as $element) {
            $classes = $this->classes($element);

            $this->assertNotContains('col-span-2', $classes, trim($element->textContent));

            if (in_array('grid', $classes, true)) {
                $grids++;
                $this->assertContains('grid-cols-1', $classes, implode(' ', $classes));
            }
        }

        $this->assertGreaterThan(0, $grids);
    }

    private function createPickerItems(int $count): void
    {
        Skill::factory()->count($count)->create(['team_id' => $this->team->id, 'status' => 'active']);
        Tool::factory()->count($count)->create(['team_id' => $this->team->id, 'status' => 'active']);

        for ($i = 1; $i <= $count; $i++) {
            GitRepository::create([
                'team_id' => $this->team->id,
                'name' => "Repo {$i}",
                'url' => "https://github.com/example/repo-{$i}",
                'provider' => 'github',
                'mode' => 'api_only',
                'default_branch' => 'main',
                'config' => [],
                'status' => 'active',
            ]);
        }
    }

    private function assertFieldGridsAreFilled(string $html): void
    {
        $xpath = $this->parse($html);
        $checked = 0;

        foreach ($this->elementsWithClassAttribute($xpath) as $element) {
            $classes = $this->classes($element);

            if (! in_array('grid', $classes, true)) {
                continue;
            }

            $children = [];
            foreach ($element->childNodes as $child) {
                if ($child instanceof DOMElement) {
                    $children[] = $child->tagName;
                }
            }

            // Items of an Alpine <template> grid are rendered in the browser.
            if (in_array('template', $children, true)) {
                continue;
            }

            foreach ($classes as $class) {
                if (preg_match('/^sm:grid-cols-(\d+)$/', $class, $matches)) {
                    $checked++;
                    $this->assertSame(
                        0,
                        count($children) % (int) $matches[1],
                        count($children).' children in a grid with '.$matches[1].' columns: '.trim($element->textContent),
                    );
                }
            }
        }

        $this->assertGreaterThan(0, $checked);
    }

    private function parse(string $html): DOMXPath
    {
        $previous = libxml_use_internal_errors(true);
        $document = new DOMDocument;
        $document->loadHTML('<?xml encoding="utf-8" ?>'.$html);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        return new DOMXPath($document);
    }

    /**
     * @return list<DOMElement>
     */
    private function elementsWithClassAttribute(DOMXPath $xpath, string $query = '//*[@class]'): array
    {
        $elements = [];

        foreach ($xpath->query($query) ?: [] as $node) {
            if ($node instanceof DOMElement) {
                $elements[] = $node;
            }
        }

        return $elements;
    }

    /**
     * @return list<string>
     */
    private function classes(DOMElement $element): array
    {
        return preg_split('/\s+/', $element->getAttribute('class'), -1, PREG_SPLIT_NO_EMPTY) ?: [];
    }

    /**
     * @return list<string>
     */
    private function pickerGridClasses(DOMXPath $xpath, string $label): array
    {
        return $this->classes($this->pickerGrid($xpath, $label));
    }

    private function pickerGrid(DOMXPath $xpath, string $label): DOMElement
    {
        $grids = $this->elementsWithClassAttribute(
            $xpath,
            '//label[normalize-space()="'.$label.'"]/..//div[contains(concat(" ", normalize-space(@class), " "), " grid ")]',
        );

        $this->assertCount(1, $grids, $label);

        return $grids[0];
    }
}

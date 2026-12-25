<?php

namespace Tests\Feature\Livewire;

use App\Domain\Agent\Models\Agent;
use App\Domain\Experiment\Models\Experiment;
use App\Domain\Shared\Models\Team;
use App\Livewire\Agents\AgentListPage;
use App\Livewire\Credentials\CredentialListPage;
use App\Livewire\Experiments\ExperimentListPage;
use App\Livewire\Skills\SkillListPage;
use App\Livewire\Websites\WebsiteListPage;
use App\Livewire\Workflows\WorkflowListPage;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use Tests\TestCase;

class ListPagesPhoneLayoutTest extends TestCase
{
    use RefreshDatabase;

    private Team $team;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();

        $this->user = User::factory()->create();
        $this->team = Team::create([
            'name' => 'Phone Layout Team',
            'slug' => 'phone-layout-team-'.uniqid(),
            'owner_id' => $this->user->id,
            'settings' => [],
        ]);
        $this->team->users()->attach($this->user->id, ['role' => 'owner']);
        $this->user->update(['current_team_id' => $this->team->id]);
        $this->actingAs($this->user);
    }

    /** @return array<string, array{0: class-string}> */
    public static function searchPages(): array
    {
        return [
            'agents' => [AgentListPage::class],
            'experiments' => [ExperimentListPage::class],
        ];
    }

    /** @param  class-string  $component */
    #[DataProvider('searchPages')]
    public function test_search_wrapper_is_full_width_on_phones(string $component): void
    {
        Livewire::test($component)
            ->assertSeeHtml('relative min-w-full flex-1 sm:min-w-48')
            ->assertDontSeeHtml('<div class="relative flex-1">');
    }

    public function test_no_list_page_uses_the_squeezable_search_wrapper(): void
    {
        $directory = dirname(__DIR__, 3).'/resources/views/livewire';
        $files = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($directory, RecursiveDirectoryIterator::SKIP_DOTS),
        );
        $offenders = [];
        $scanned = 0;

        foreach ($files as $file) {
            if (! str_ends_with($file->getPathname(), '.blade.php')) {
                continue;
            }

            $scanned++;

            if (str_contains((string) file_get_contents($file->getPathname()), '<div class="relative flex-1">')) {
                $offenders[] = substr($file->getPathname(), strlen($directory) + 1);
            }
        }

        $this->assertGreaterThan(0, $scanned);
        $this->assertSame([], $offenders);
    }

    /** @return array<string, array{0: class-string, 1?: array<string, bool>}> */
    public static function emptyTables(): array
    {
        return [
            'agents' => [AgentListPage::class],
            'deleted agents' => [AgentListPage::class, ['showDeleted' => true]],
            'experiments' => [ExperimentListPage::class],
            'skills' => [SkillListPage::class],
            'workflows' => [WorkflowListPage::class],
            'credentials' => [CredentialListPage::class],
            'websites' => [WebsiteListPage::class],
        ];
    }

    /**
     * @param  class-string  $component
     * @param  array<string, bool>  $properties
     */
    #[DataProvider('emptyTables')]
    public function test_empty_table_uses_auto_layout_on_phones(string $component, array $properties = []): void
    {
        $test = Livewire::test($component);

        foreach ($properties as $property => $value) {
            $test->set($property, $value);
        }

        $test->assertSeeHtml('w-full table-auto md:table-fixed divide-y');
    }

    public function test_table_with_rows_keeps_fixed_layout(): void
    {
        Agent::factory()->create([
            'team_id' => $this->team->id,
            'name' => 'Layout Bot',
        ]);
        Experiment::factory()->create([
            'team_id' => $this->team->id,
            'user_id' => $this->user->id,
            'title' => 'Layout Experiment',
        ]);

        $pages = [
            AgentListPage::class => 'Layout Bot',
            ExperimentListPage::class => 'Layout Experiment',
        ];

        foreach ($pages as $component => $row) {
            Livewire::test($component)
                ->assertSee($row)
                ->assertSeeHtml('w-full table-fixed')
                ->assertDontSeeHtml('table-auto');
        }
    }
}

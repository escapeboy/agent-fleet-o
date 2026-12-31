<?php

namespace Tests\Feature\Livewire;

use App\Domain\Shared\Models\Team;
use App\Livewire\Agents\AgentListPage;
use App\Livewire\Credentials\CredentialListPage;
use App\Livewire\Crews\CrewListPage;
use App\Livewire\Experiments\ExperimentListPage;
use App\Livewire\Projects\ProjectListPage;
use App\Livewire\Skills\SkillListPage;
use App\Livewire\Workflows\WorkflowListPage;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class ListEmptyStateTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $user = User::factory()->create();
        $team = Team::create([
            'name' => 'Empty State Team',
            'slug' => 'empty-state-team-'.uniqid(),
            'owner_id' => $user->id,
            'settings' => [],
        ]);
        $team->users()->attach($user->id, ['role' => 'owner']);
        $user->update(['current_team_id' => $team->id]);
        $this->actingAs($user);
    }

    /**
     * @return array<string, array{0: class-string, 1: string, 2: string|null, 3: array<string, string>}>
     */
    public static function listPages(): array
    {
        return [
            'agents' => [AgentListPage::class, 'agents', 'agents.create', ['search' => '', 'statusFilter' => '', 'scopeFilter' => 'all', 'ownerFilter' => '', 'lastRunFilter' => '']],
            'crews' => [CrewListPage::class, 'crews', 'crews.create', ['search' => '', 'statusFilter' => '']],
            'workflows' => [WorkflowListPage::class, 'workflows', 'workflows.create', ['search' => '', 'statusFilter' => '']],
            'experiments' => [ExperimentListPage::class, 'experiments', null, ['search' => '', 'statusFilter' => '', 'trackFilter' => '']],
            'skills' => [SkillListPage::class, 'skills', 'skills.create', ['search' => '', 'typeFilter' => '', 'statusFilter' => '', 'frameworkFilter' => '']],
            'credentials' => [CredentialListPage::class, 'credentials', 'credentials.create', ['search' => '', 'typeFilter' => '', 'statusFilter' => '', 'creatorSourceFilter' => '']],
            'projects' => [ProjectListPage::class, 'projects', 'projects.create', ['search' => '', 'statusFilter' => '', 'typeFilter' => '']],
        ];
    }

    /**
     * @param  class-string  $component
     * @param  array<string, string>  $defaults
     */
    #[DataProvider('listPages')]
    public function test_unfiltered_empty_list_invites_creation(string $component, string $noun, ?string $createRoute, array $defaults): void
    {
        $test = Livewire::test($component)
            ->assertSee("No {$noun} yet.")
            ->assertDontSee('Clear filters')
            ->assertDontSee("No {$noun} match your search or filters.");

        if ($createRoute !== null) {
            $test->assertSee('Create your first one')
                ->assertSeeHtml('href="'.route($createRoute).'"');
        } else {
            $test->assertSeeHtml('wire:click="$set(\'showCreateForm\', true)"');
        }
    }

    /**
     * @param  class-string  $component
     * @param  array<string, string>  $defaults
     */
    #[DataProvider('listPages')]
    public function test_filtered_empty_list_offers_clear_filters(string $component, string $noun, ?string $createRoute, array $defaults): void
    {
        $test = Livewire::test($component);

        foreach ($defaults as $property => $default) {
            if ($property !== 'search') {
                $test->set($property, $default === 'all' ? 'team' : 'no-such-value');
            }
        }

        $test->assertSee("No {$noun} match your search or filters.")
            ->assertSee('Clear filters')
            ->assertSeeHtml('wire:click="clearFilters"')
            ->assertDontSee("No {$noun} yet.");

        $test->call('clearFilters');

        foreach ($defaults as $property => $default) {
            $test->assertSet($property, $default);
        }

        $test->assertSee("No {$noun} yet.")
            ->assertDontSee('Clear filters');
    }

    /**
     * @param  class-string  $component
     * @param  array<string, string>  $defaults
     */
    #[DataProvider('listPages')]
    public function test_single_filter_marks_list_as_filtered(string $component, string $noun, ?string $createRoute, array $defaults): void
    {
        Livewire::test($component)
            ->set('statusFilter', 'no-such-status')
            ->assertSee("No {$noun} match your search or filters.")
            ->call('clearFilters')
            ->assertSet('statusFilter', '')
            ->assertSee("No {$noun} yet.");
    }
}

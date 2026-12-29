<?php

declare(strict_types=1);

namespace Tests\Feature\Livewire\Crews;

use App\Domain\Agent\Models\Agent;
use App\Domain\Crew\Enums\CrewStatus;
use App\Domain\Crew\Models\Crew;
use App\Domain\Crew\Models\CrewMember;
use App\Domain\Crew\Support\CrewYamlSerializer;
use App\Domain\Shared\Models\Team;
use App\Livewire\Crews\CrewListPage;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Symfony\Component\Yaml\Yaml;
use Tests\TestCase;

class CrewListYamlImportTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private Team $team;

    protected function setUp(): void
    {
        parent::setUp();

        $this->user = User::factory()->create();
        $this->team = Team::factory()->create(['owner_id' => $this->user->id]);
        $this->user->update(['current_team_id' => $this->team->id]);
        $this->team->users()->attach($this->user, ['role' => 'owner']);
        $this->actingAs($this->user);

        Storage::fake('tmp-for-tests');
    }

    public function test_pasted_yaml_creates_a_draft_crew_and_redirects(): void
    {
        $this->makeAgents();

        $test = Livewire::test(CrewListPage::class)
            ->set('showImportModal', true)
            ->set('yamlImport', $this->yaml())
            ->call('importYaml')
            ->assertHasNoErrors()
            ->assertSet('showImportModal', false)
            ->assertSet('yamlImport', '');

        $this->assertImported($test);
    }

    public function test_uploaded_yaml_file_creates_the_same_crew(): void
    {
        $this->makeAgents();

        $test = Livewire::test(CrewListPage::class)
            ->set('showImportModal', true)
            ->set('importFile', UploadedFile::fake()->createWithContent('team.yaml', $this->yaml()))
            ->call('importYaml')
            ->assertHasNoErrors()
            ->assertSet('importFile', null);

        $this->assertImported($test);
    }

    public function test_uploaded_file_with_a_byte_order_mark_is_imported(): void
    {
        $this->makeAgents();

        $test = Livewire::test(CrewListPage::class)
            ->set('showImportModal', true)
            ->set('importFile', UploadedFile::fake()->createWithContent('team.yaml', "\xEF\xBB\xBF".$this->yaml()))
            ->call('importYaml')
            ->assertHasNoErrors();

        $this->assertImported($test);
    }

    public function test_chosen_file_can_be_removed_to_import_the_pasted_yaml(): void
    {
        $this->makeAgents();

        $test = Livewire::test(CrewListPage::class)
            ->set('showImportModal', true)
            ->assertDontSee('Remove file')
            ->set('importFile', UploadedFile::fake()->createWithContent('team.txt', 'x'))
            ->set('yamlImport', $this->yaml())
            ->call('importYaml')
            ->assertHasErrors('importFile')
            ->assertSee('team.txt')
            ->assertSee('Remove file')
            ->set('importFile', null)
            ->assertDontSee('Remove file')
            ->call('importYaml')
            ->assertHasNoErrors();

        $this->assertImported($test);
    }

    public function test_user_without_a_team_is_forbidden(): void
    {
        $this->actingAs(User::factory()->create(['current_team_id' => null]));

        Livewire::test(CrewListPage::class)
            ->set('yamlImport', $this->yaml())
            ->call('importYaml')
            ->assertForbidden();

        $this->assertNothingCreated();
    }

    public function test_missing_agents_are_all_shown_and_nothing_is_created(): void
    {
        $yaml = $this->yaml('ghost-lead', 'ghost-worker');

        Livewire::test(CrewListPage::class)
            ->set('showImportModal', true)
            ->set('yamlImport', $yaml)
            ->call('importYaml')
            ->assertHasErrors('yamlImport')
            ->assertSet('showImportModal', true)
            ->assertSet('yamlImport', $yaml)
            ->assertSee('These agents were not found in this team: ghost-lead, ghost-worker.')
            ->assertNoRedirect();

        $this->assertNothingCreated();
    }

    public function test_agent_of_another_team_is_reported_as_missing(): void
    {
        $otherOwner = User::factory()->create();
        $otherTeam = Team::factory()->create(['owner_id' => $otherOwner->id]);
        Agent::factory()->for($otherTeam)->create(['name' => 'Lead', 'slug' => 'lead']);
        Agent::factory()->for($this->team)->create(['name' => 'Writer', 'slug' => 'writer']);

        Livewire::test(CrewListPage::class)
            ->set('showImportModal', true)
            ->set('yamlImport', $this->yaml())
            ->call('importYaml')
            ->assertSee('These agents were not found in this team: lead.')
            ->assertNoRedirect();

        $this->assertNothingCreated();
    }

    public function test_invalid_documents_give_an_error_and_create_nothing(): void
    {
        $this->makeAgents();

        $cases = [
            'Invalid YAML' => "apiVersion: fleetq.io/v1\nkind: Crew\nspec: [oops\n",
            'kind must be' => str_replace('kind: Crew', 'kind: Agent', $this->yaml()),
            'too large' => str_repeat('#', CrewYamlSerializer::MAX_BYTES + 1),
        ];

        foreach ($cases as $message => $yaml) {
            Livewire::test(CrewListPage::class)
                ->set('showImportModal', true)
                ->set('yamlImport', $yaml)
                ->call('importYaml')
                ->assertHasErrors('yamlImport')
                ->assertSee($message)
                ->assertNoRedirect();
        }

        $this->assertNothingCreated();
    }

    public function test_submitting_nothing_gives_an_error(): void
    {
        Livewire::test(CrewListPage::class)
            ->set('showImportModal', true)
            ->set('yamlImport', "  \n ")
            ->call('importYaml')
            ->assertHasErrors('yamlImport')
            ->assertSee('Choose a YAML file or paste the YAML.')
            ->assertNoRedirect();

        $this->assertNothingCreated();
    }

    public function test_wrong_extension_or_oversized_file_is_rejected(): void
    {
        $this->makeAgents();

        $files = [
            UploadedFile::fake()->createWithContent('team.txt', $this->yaml()),
            UploadedFile::fake()->createWithContent('team.yaml', $this->yaml().str_repeat("#\n", 40000)),
        ];

        foreach ($files as $file) {
            Livewire::test(CrewListPage::class)
                ->set('showImportModal', true)
                ->set('importFile', $file)
                ->call('importYaml')
                ->assertHasErrors('importFile')
                ->assertNoRedirect();
        }

        $this->assertNothingCreated();
    }

    public function test_viewer_sees_no_button_and_is_forbidden(): void
    {
        $this->makeAgents();
        $this->actingAsRole('viewer');

        Livewire::test(CrewListPage::class)
            ->assertDontSeeHtml("\$set('showImportModal', true)")
            ->set('yamlImport', $this->yaml())
            ->call('importYaml')
            ->assertForbidden();

        $this->assertNothingCreated();
    }

    public function test_member_sees_the_button_and_can_import(): void
    {
        $this->makeAgents();
        $member = $this->actingAsRole('member');

        Livewire::test(CrewListPage::class)
            ->assertSeeHtml("\$set('showImportModal', true)")
            ->set('yamlImport', $this->yaml())
            ->call('importYaml')
            ->assertHasNoErrors();

        $this->assertSame($member->id, Crew::withoutGlobalScopes()->sole()->user_id);
    }

    public function test_dialog_is_accessible_and_closing_it_clears_the_input(): void
    {
        Livewire::test(CrewListPage::class)
            ->assertDontSeeHtml('crew-import-modal-title')
            ->set('showImportModal', true)
            ->assertSeeHtml('role="dialog"')
            ->assertSeeHtml('aria-labelledby="crew-import-modal-title"')
            ->set('yamlImport', 'nonsense')
            ->set('importFile', UploadedFile::fake()->createWithContent('team.txt', 'x'))
            ->call('importYaml')
            ->assertHasErrors('importFile')
            ->call('closeImport')
            ->assertHasNoErrors()
            ->assertSet('showImportModal', false)
            ->assertSet('yamlImport', '')
            ->assertSet('importFile', null)
            ->assertDontSeeHtml('crew-import-modal-title');
    }

    private function actingAsRole(string $role): User
    {
        $user = User::factory()->create(['current_team_id' => $this->team->id]);
        $this->team->users()->attach($user, ['role' => $role]);
        $this->actingAs($user);

        return $user;
    }

    private function makeAgents(): void
    {
        Agent::factory()->for($this->team)->create(['name' => 'Lead', 'slug' => 'lead']);
        Agent::factory()->for($this->team)->create(['name' => 'Writer', 'slug' => 'writer']);
    }

    private function yaml(string $coordinator = 'lead', string $worker = 'writer'): string
    {
        return Yaml::dump([
            'apiVersion' => 'fleetq.io/v1',
            'kind' => 'Crew',
            'metadata' => ['name' => 'Imported crew', 'description' => null],
            'spec' => [
                'process_type' => 'hierarchical',
                'max_task_iterations' => 3,
                'quality_threshold' => 0.7,
                'settings' => [],
                'coordinator' => ['agent' => $coordinator],
                'qa' => null,
                'members' => [['agent' => $worker, 'role' => 'worker']],
            ],
        ], 10, 2);
    }

    private function assertImported(Testable $test): void
    {
        $crew = Crew::withoutGlobalScopes()->sole();
        $this->assertSame('Imported crew', $crew->name);
        $this->assertSame(CrewStatus::Draft, $crew->status);
        $this->assertSame($this->team->id, $crew->team_id);
        $this->assertSame($this->user->id, $crew->user_id);
        $this->assertSame(1, CrewMember::query()->where('crew_id', $crew->id)->count());
        $test->assertRedirect(route('crews.show', $crew));
    }

    private function assertNothingCreated(): void
    {
        $this->assertSame(0, Crew::withoutGlobalScopes()->count());
        $this->assertSame(0, CrewMember::query()->count());
    }
}

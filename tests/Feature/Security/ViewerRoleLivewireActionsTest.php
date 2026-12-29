<?php

declare(strict_types=1);

namespace Tests\Feature\Security;

use App\Domain\Agent\Models\Agent;
use App\Domain\Crew\Enums\CrewExecutionStatus;
use App\Domain\Crew\Enums\CrewProcessType;
use App\Domain\Crew\Models\Crew;
use App\Domain\Crew\Models\CrewExecution;
use App\Domain\Experiment\Actions\RetryFromStepAction;
use App\Domain\Experiment\Models\Experiment;
use App\Domain\Experiment\Models\PlaybookStep;
use App\Domain\Experiment\Models\WorkflowSnapshot;
use App\Domain\Marketplace\Actions\InstallFromMarketplaceAction;
use App\Domain\Marketplace\Models\MarketplaceListing;
use App\Domain\Marketplace\Models\MarketplaceReview;
use App\Domain\Shared\Models\ContactChannel;
use App\Domain\Shared\Models\ContactIdentity;
use App\Domain\Shared\Models\Team;
use App\Domain\Signal\Actions\StructureSignalWithAiAction;
use App\Domain\Signal\Connectors\ManualSignalConnector;
use App\Domain\Signal\Models\Signal;
use App\Domain\Tool\Actions\CreateToolAction;
use App\Domain\Tool\Services\McpRegistryClient;
use App\Domain\Workflow\Models\Workflow;
use App\Domain\Workflow\Models\WorkflowNode;
use App\Livewire\Crews\CrewExecutionPanel;
use App\Livewire\Experiments\ExperimentTasksPanel;
use App\Livewire\Experiments\WorkflowProgressPanel;
use App\Livewire\Experiments\WorkflowTimeline;
use App\Livewire\Marketplace\MarketplaceBrowsePage;
use App\Livewire\Marketplace\MarketplaceDetailPage;
use App\Livewire\Signals\ContactDetailPage;
use App\Livewire\Signals\ManualSignalForm;
use App\Livewire\Signals\SignalBrowserPage;
use App\Livewire\Tools\McpMarketplacePage;
use App\Mcp\Tools\Agent\AgentDryRunTool;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Livewire\Livewire;
use Mockery;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Fixtures shared with ViewerRoleHiddenButtonsTest, which requires this file.
 */
trait BuildsViewerFixtures
{
    private User $user;

    private Team $team;

    private function actAsRole(string $role): void
    {
        $this->user = User::factory()->create();
        $this->team = Team::factory()->create();
        $this->user->update(['current_team_id' => $this->team->id]);
        $this->team->users()->attach($this->user, ['role' => $role]);
        $this->actingAs($this->user);
    }

    private function makeExecution(CrewExecutionStatus $status): CrewExecution
    {
        $agent = Agent::factory()->for($this->team)->create();
        $crew = Crew::factory()->for($this->team)->create([
            'coordinator_agent_id' => $agent->id,
            'qa_agent_id' => $agent->id,
        ]);

        $execution = CrewExecution::withoutGlobalScopes()->create([
            'team_id' => $this->team->id,
            'crew_id' => $crew->id,
            'goal' => 'Viewer role',
            'status' => $status,
            'config_snapshot' => ['process_type' => CrewProcessType::Sequential->value],
            'total_cost_credits' => 0,
            'coordinator_iterations' => 0,
            'delegation_depth' => 0,
        ]);

        // Fake after the fixtures: agent creation queues an unrelated job.
        Bus::fake();

        return $execution;
    }

    /**
     * A workflow experiment with one failed step.
     *
     * @return array{Experiment, PlaybookStep, string}
     */
    private function makeFailedStep(): array
    {
        $workflow = Workflow::factory()->create(['team_id' => $this->team->id]);
        $node = WorkflowNode::factory()->create(['workflow_id' => $workflow->id]);
        $agent = Agent::factory()->for($this->team)->create();
        $experiment = Experiment::factory()->create([
            'team_id' => $this->team->id,
            'user_id' => $this->user->id,
            'workflow_id' => $workflow->id,
            'constraints' => ['workflow_graph' => [
                'nodes' => [['id' => $node->id, 'type' => 'agent', 'label' => 'Step one']],
                'edges' => [],
            ]],
        ]);
        $step = PlaybookStep::create([
            'experiment_id' => $experiment->id,
            'agent_id' => $agent->id,
            'workflow_node_id' => $node->id,
            'order' => 1,
            'status' => 'failed',
        ]);

        return [$experiment, $step, $node->id];
    }

    private function makeSnapshot(Experiment $experiment, PlaybookStep $step): WorkflowSnapshot
    {
        return WorkflowSnapshot::create([
            'team_id' => $this->team->id,
            'experiment_id' => $experiment->id,
            'playbook_step_id' => $step->id,
            'event_type' => 'step_failed',
            'sequence' => 1,
            'graph_state' => [],
            'step_input' => ['input' => 'hello'],
            'created_at' => now(),
        ]);
    }

    /**
     * @return array{ContactIdentity, ContactChannel}
     */
    private function makeContact(): array
    {
        $contact = ContactIdentity::create(['team_id' => $this->team->id, 'display_name' => 'Target']);
        $channel = ContactChannel::create([
            'team_id' => $this->team->id,
            'contact_identity_id' => $contact->id,
            'channel' => 'telegram',
            'external_id' => $contact->id,
        ]);

        return [$contact, $channel];
    }

    private function makeSignal(): Signal
    {
        return Signal::factory()->create(['team_id' => $this->team->id, 'experiment_id' => null]);
    }

    private function makeListing(string $type = 'skill'): MarketplaceListing
    {
        return MarketplaceListing::factory()->create(['type' => $type]);
    }
}

class ViewerRoleLivewireActionsTest extends TestCase
{
    use BuildsViewerFixtures, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->actAsRole('viewer');
    }

    #[DataProvider('crewActions')]
    public function test_viewer_cannot_change_a_crew_run(string $method, CrewExecutionStatus $status): void
    {
        $execution = $this->makeExecution($status);

        Livewire::test(CrewExecutionPanel::class, ['executionId' => $execution->id])
            ->call($method)
            ->assertForbidden();

        $this->assertSame($status, $execution->fresh()?->status);
    }

    public static function crewActions(): array
    {
        return [
            ['terminateExecution', CrewExecutionStatus::Executing],
            ['pauseExecution', CrewExecutionStatus::Executing],
            ['resumeExecution', CrewExecutionStatus::Paused],
        ];
    }

    public function test_viewer_cannot_add_a_note_to_a_crew_run(): void
    {
        $execution = $this->makeExecution(CrewExecutionStatus::Executing);

        Livewire::test(CrewExecutionPanel::class, ['executionId' => $execution->id])
            ->set('note', 'Viewer note')
            ->call('addNote')
            ->assertForbidden();

        $this->assertSame(0, $execution->chatMessages()->count());
    }

    public function test_viewer_cannot_retry_a_step(): void
    {
        [$experiment, $step] = $this->makeFailedStep();
        $this->neverCalled(RetryFromStepAction::class, 'execute');

        Livewire::test(ExperimentTasksPanel::class, ['experiment' => $experiment])
            ->call('retryStep', $step->id)
            ->assertForbidden();

        Livewire::test(WorkflowProgressPanel::class, ['experimentId' => $experiment->id])
            ->call('retryStep', $step->id)
            ->assertForbidden();
    }

    public function test_viewer_cannot_run_a_replay(): void
    {
        [$experiment, $step] = $this->makeFailedStep();
        $snapshot = $this->makeSnapshot($experiment, $step);
        $this->neverCalled(AgentDryRunTool::class, 'handle');

        Livewire::test(WorkflowTimeline::class, ['experimentId' => $experiment->id])
            ->call('openReplay', $snapshot->id)
            ->call('executeReplay')
            ->assertForbidden();
    }

    public function test_viewer_cannot_install_from_mcp_marketplace(): void
    {
        $this->fakeRegistry();
        $this->neverCalled(CreateToolAction::class, 'execute');

        Livewire::test(McpMarketplacePage::class)
            ->set('installName', 'Some tool')
            ->set('installCommand', 'npx -y some-server')
            ->call('install')
            ->assertForbidden();
    }

    public function test_viewer_cannot_merge_or_unlink_contacts(): void
    {
        [$contact, $channel] = $this->makeContact();
        [$source] = $this->makeContact();

        Livewire::test(ContactDetailPage::class, ['contact' => $contact])
            ->set('mergeTargetId', $source->id)
            ->call('merge')
            ->assertForbidden();

        Livewire::test(ContactDetailPage::class, ['contact' => $contact])
            ->call('unlinkChannel', $channel->id)
            ->assertForbidden();

        $this->assertNotNull(ContactIdentity::find($source->id));
        $this->assertSame($contact->id, $channel->fresh()?->getAttribute('contact_identity_id'));
    }

    public function test_viewer_cannot_assign_a_signal(): void
    {
        $signal = $this->makeSignal();

        Livewire::test(SignalBrowserPage::class)
            ->set('assignModalSignalId', $signal->id)
            ->set('assignUserId', $this->user->id)
            ->call('submitAssign')
            ->assertForbidden();

        $this->assertNull($signal->fresh()?->assigned_user_id);
    }

    public function test_viewer_cannot_structure_or_submit_a_manual_signal(): void
    {
        $this->neverCalled(StructureSignalWithAiAction::class, 'execute');
        $this->neverCalled(ManualSignalConnector::class, 'ingest');

        // Empty input: the gate must run before validation.
        Livewire::test(ManualSignalForm::class)
            ->call('structureWithAi')
            ->assertForbidden();

        Livewire::test(ManualSignalForm::class)
            ->set('title', 'A valid title')
            ->set('description', 'A valid description')
            ->call('submit')
            ->assertForbidden();
    }

    public function test_viewer_cannot_install_or_review_a_listing(): void
    {
        $listing = $this->makeListing();
        $this->neverCalled(InstallFromMarketplaceAction::class, 'execute');

        Livewire::test(MarketplaceDetailPage::class, ['listing' => $listing])
            ->call('install')
            ->assertForbidden();

        Livewire::test(MarketplaceDetailPage::class, ['listing' => $listing])
            ->call('submitReview')
            ->assertForbidden();

        Livewire::test(MarketplaceBrowsePage::class)
            ->call('install', $listing->id)
            ->assertForbidden();

        $this->assertSame(0, MarketplaceReview::where('listing_id', $listing->id)->count());
    }

    private function neverCalled(string $class, string $method): void
    {
        $mock = Mockery::mock($class);
        $mock->shouldNotReceive($method);
        $this->app->instance($class, $mock);
    }

    private function fakeRegistry(): void
    {
        $this->mock(McpRegistryClient::class)
            ->shouldReceive('search')
            ->andReturn(['servers' => [], 'pagination' => null, 'error' => null]);
    }
}

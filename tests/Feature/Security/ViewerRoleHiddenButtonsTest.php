<?php

declare(strict_types=1);

namespace Tests\Feature\Security;

use App\Domain\Crew\Enums\CrewExecutionStatus;
use App\Domain\Tool\Services\McpRegistryClient;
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
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

require_once __DIR__.'/ViewerRoleLivewireActionsTest.php';

class ViewerRoleHiddenButtonsTest extends TestCase
{
    use BuildsViewerFixtures, RefreshDatabase;

    #[DataProvider('roles')]
    public function test_crew_panel_controls(string $role, bool $visible): void
    {
        $this->actAsRole($role);

        $cases = [
            [CrewExecutionStatus::Paused, ['wire:click="resumeExecution"', 'wire:submit="addNote"']],
            [CrewExecutionStatus::Failed, ['wire:click="resumeFailedExecution"']],
            [CrewExecutionStatus::Executing, ['wire:click="pauseExecution"', 'wire:click="terminateExecution"', 'wire:submit="addNote"']],
        ];

        foreach ($cases as [$status, $targets]) {
            $execution = $this->makeExecution($status);
            $page = Livewire::test(CrewExecutionPanel::class, ['executionId' => $execution->id]);
            $this->assertControls($page, $targets, $visible);
        }
    }

    #[DataProvider('roles')]
    public function test_step_retry_and_replay_controls(string $role, bool $visible): void
    {
        $this->actAsRole($role);
        [$experiment, $step, $nodeId] = $this->makeFailedStep();
        $snapshot = $this->makeSnapshot($experiment, $step);
        $retry = ["wire:click=\"retryStep('{$step->id}')\""];

        $tasks = Livewire::test(ExperimentTasksPanel::class, ['experiment' => $experiment])
            ->call('toggleTask', $step->id);
        $this->assertControls($tasks, $retry, $visible);

        $progress = Livewire::test(WorkflowProgressPanel::class, ['experimentId' => $experiment->id])
            ->call('toggleNode', $nodeId);
        $this->assertControls($progress, $retry, $visible);

        $timeline = Livewire::test(WorkflowTimeline::class, ['experimentId' => $experiment->id])
            ->call('selectSnapshot', $snapshot->id)
            ->assertSee('Graph State');
        $this->assertControls($timeline, ["wire:click=\"openReplay('{$snapshot->id}')\""], $visible);

        $timeline->call('openReplay', $snapshot->id)->assertSee('Replay snapshot with overrides');
        $this->assertControls($timeline, ['wire:click="executeReplay"'], $visible);
    }

    #[DataProvider('roles')]
    public function test_mcp_marketplace_controls(string $role, bool $visible): void
    {
        $this->actAsRole($role);
        $server = [
            'id' => 'acme/server', 'name' => 'Acme', 'description' => 'Test server', 'icon_url' => null,
            'verified' => false, 'use_count' => 0, 'remote' => false, 'homepage' => null,
            'deployment_url' => null, 'tools' => [],
        ];
        $client = $this->mock(McpRegistryClient::class);
        $client->shouldReceive('search')->andReturn(['servers' => [$server], 'pagination' => null, 'error' => null]);
        $client->shouldReceive('getServer')->andReturn($server);

        $page = Livewire::test(McpMarketplacePage::class)->assertSee('Acme');
        $this->assertControls($page, ["wire:click=\"openInstall('acme/server')\""], $visible);

        $page->call('openInstall', 'acme/server');
        $this->assertControls($page, ['wire:click="install"'], $visible);
    }

    #[DataProvider('roles')]
    public function test_contact_controls(string $role, bool $visible): void
    {
        $this->actAsRole($role);
        [$contact, $channel] = $this->makeContact();

        $page = Livewire::test(ContactDetailPage::class, ['contact' => $contact])->assertSee('Linked Channels');
        $this->assertControls($page, [
            'wire:click="toggleMergeModal"',
            "wire:click=\"unlinkChannel('{$channel->id}')\"",
        ], $visible);

        $page->call('toggleMergeModal');
        $this->assertControls($page, ['wire:click="merge"'], $visible);
    }

    #[DataProvider('roles')]
    public function test_signal_controls(string $role, bool $visible): void
    {
        $this->actAsRole($role);
        $signal = $this->makeSignal();

        $page = Livewire::test(SignalBrowserPage::class)
            ->call('selectSignal', $signal->id)
            ->assertSee('Signal Detail');
        $this->assertControls($page, ["wire:click=\"openAssignModal('{$signal->id}')\""], $visible);

        $page->set('showAssignModal', true);
        $this->assertControls($page, ['wire:click="submitAssign"'], $visible);

        $form = Livewire::test(ManualSignalForm::class)->assertSee('Structured fields');
        $this->assertControls($form, ['wire:click="structureWithAi"', 'wire:click="submit"'], $visible);
    }

    #[DataProvider('roles')]
    public function test_marketplace_controls(string $role, bool $visible): void
    {
        $this->actAsRole($role);
        $listing = $this->makeListing();
        $bundle = $this->makeListing('bundle');

        $browse = Livewire::test(MarketplaceBrowsePage::class)->assertSee($listing->name)->assertSee('Solution Packs');
        $this->assertControls($browse, [
            "wire:click=\"install('{$listing->id}')\"",
            "wire:click=\"install('{$bundle->id}')\"",
        ], $visible);

        $detail = Livewire::test(MarketplaceDetailPage::class, ['listing' => $listing]);
        $this->assertControls($detail, ['wire:click="install"'], $visible);

        $detail->set('activeTab', 'reviews')->assertSee('No reviews yet');
        $this->assertControls($detail, ['wire:click="submitReview"'], $visible);
    }

    public static function roles(): array
    {
        return [
            'viewer' => ['viewer', false],
            'member' => ['member', true],
        ];
    }

    /**
     * @param  list<string>  $targets
     */
    private function assertControls(Testable $page, array $targets, bool $visible): void
    {
        foreach ($targets as $target) {
            $visible ? $page->assertSeeHtml($target) : $page->assertDontSeeHtml($target);
        }
    }
}

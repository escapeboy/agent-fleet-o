<?php

namespace Tests\Feature\Livewire;

use App\Domain\Approval\Actions\CreateApprovalRequestAction;
use App\Domain\Approval\Jobs\SendApprovalChatLinksJob;
use App\Domain\Experiment\Models\Experiment;
use App\Domain\Shared\Enums\TeamRole;
use App\Domain\Shared\Models\Team;
use App\Livewire\Teams\TeamSettingsPage;
use App\Models\User;
use Cloud\Livewire\Teams\CloudTeamSettingsPage;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;
use Tests\TestCase;

class TeamApprovalChatLinksSettingTest extends TestCase
{
    use RefreshDatabase;

    private Team $team;

    private function loggedIn(TeamRole $role = TeamRole::Owner): User
    {
        $owner = User::factory()->create();
        $this->team = Team::create([
            'name' => 'ChatApprovalTeam',
            'slug' => 'chat-approval-team',
            'owner_id' => $owner->id,
            'settings' => ['chatbot_enabled' => true],
        ]);
        $this->team->users()->attach($owner, ['role' => TeamRole::Owner->value]);

        $user = $owner;
        if ($role !== TeamRole::Owner) {
            $user = User::factory()->create();
            $this->team->users()->attach($user, ['role' => $role->value]);
        }
        $user->update(['current_team_id' => $this->team->id]);
        $this->actingAs($user);

        return $user;
    }

    private function pageClass(): string
    {
        return class_exists(CloudTeamSettingsPage::class) ? CloudTeamSettingsPage::class : TeamSettingsPage::class;
    }

    public function test_renders_unchecked_checkbox_when_setting_missing(): void
    {
        $this->loggedIn();

        Livewire::test($this->pageClass())
            ->assertSee('Send approvals to your chat connectors with Approve and Reject buttons')
            ->assertSet('approvalChatLinks', false);
    }

    public function test_standard_settings_page_includes_the_channel_panel(): void
    {
        if (class_exists(CloudTeamSettingsPage::class)) {
            $this->markTestSkipped('The host application replaces the settings page.');
        }
        $this->loggedIn();

        Livewire::test(TeamSettingsPage::class)
            // The panel's own text: rendered only when the component is included.
            ->assertSee('No channel will receive approvals');
    }

    public function test_card_says_agent_action_proposals_are_included(): void
    {
        $this->loggedIn();

        Livewire::test($this->pageClass())
            ->assertSee('Agent action proposals are included')
            ->assertSee('get only an inbox link');
    }

    public function test_owner_can_enable_and_disable_chat_approval_links(): void
    {
        $this->loggedIn();

        Livewire::test($this->pageClass())
            ->set('approvalChatLinks', true)
            ->call('saveApprovalChatLinks')
            ->assertHasNoErrors();

        $settings = $this->team->fresh()->settings;
        $this->assertTrue($settings['approval_chat_links']);
        $this->assertTrue($settings['chatbot_enabled']);

        Livewire::test($this->pageClass())
            ->assertSet('approvalChatLinks', true)
            ->set('approvalChatLinks', false)
            ->call('saveApprovalChatLinks');

        $this->assertFalse($this->team->fresh()->settings['approval_chat_links']);
    }

    public function test_viewer_cannot_enable_chat_approval_links(): void
    {
        $this->loggedIn(TeamRole::Viewer);

        Livewire::test($this->pageClass())
            ->set('approvalChatLinks', true)
            ->call('saveApprovalChatLinks')
            ->assertForbidden();

        $this->assertArrayNotHasKey('approval_chat_links', $this->team->fresh()->settings);
    }

    public function test_enabled_setting_makes_new_approval_dispatch_chat_links_job(): void
    {
        $this->loggedIn();

        Livewire::test($this->pageClass())
            ->set('approvalChatLinks', true)
            ->call('saveApprovalChatLinks');

        Queue::fake();
        $experiment = Experiment::factory()->create(['team_id' => $this->team->id]);
        $approval = app(CreateApprovalRequestAction::class)->execute($experiment);

        Queue::assertPushed(SendApprovalChatLinksJob::class, fn ($job) => $job->approvalRequestId === $approval->id);
    }
}

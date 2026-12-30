<?php

namespace Tests\Feature\Livewire\Shared;

use App\Domain\Shared\Models\Team;
use App\Domain\Shared\Services\NotificationPreferencesService;
use App\Livewire\Shared\NotificationPreferencesPage;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class NotificationPreferencesPageTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
        $this->user = User::factory()->create();
        $team = Team::factory()->create(['owner_id' => $this->user->id]);
        $team->users()->attach($this->user, ['role' => 'owner']);
        $this->user->update(['current_team_id' => $team->id]);
    }

    public function test_page_renders_a_label_for_every_type(): void
    {
        $component = Livewire::actingAs($this->user)->test(NotificationPreferencesPage::class)->assertOk();

        $component->assertSee('Provider key rejected')->assertSee('API token expiring');

        foreach (array_keys(NotificationPreferencesService::availableChannels()) as $type) {
            $component->assertDontSeeHtml(">\n                                    {$type}\n");
        }
    }

    public function test_crew_alert_types_are_labelled_and_can_be_switched_off(): void
    {
        $component = Livewire::actingAs($this->user)->test(NotificationPreferencesPage::class)
            ->assertSee('Crew execution failed')
            ->assertSee('Crew run stuck / paused')
            ->assertSeeHtml('wire:model="preferences.crew.stuck.push"')
            ->assertSet('preferences.crew.stuck.push', true);

        // The path the checkbox is bound to, as the browser sends it.
        $component->set('preferences.crew.stuck.push', false)->call('save')->assertHasNoErrors();

        $this->assertFalse($this->user->refresh()->prefersChannel('crew.stuck', 'push'));
        $this->assertTrue($this->user->prefersChannel('crew.stuck', 'mail'));
    }

    public function test_stopped_project_notice_is_labelled_and_mail_can_be_switched_off(): void
    {
        $component = Livewire::actingAs($this->user)->test(NotificationPreferencesPage::class)
            ->assertSee('Project stopped after repeated failures')
            ->assertSeeHtml('wire:model="preferences.project.schedule.stopped.mail"')
            ->assertSet('preferences.project.schedule.stopped.mail', true);

        $component->set('preferences.project.schedule.stopped.mail', false)->call('save')->assertHasNoErrors();

        $this->assertFalse($this->user->refresh()->prefersChannel('project.schedule.stopped', 'mail'));
        $this->assertTrue($this->user->prefersChannel('project.schedule.stopped', 'in_app'));
    }

    public function test_saving_the_full_form_still_turns_channels_off(): void
    {
        $component = Livewire::actingAs($this->user)->test(NotificationPreferencesPage::class);
        $preferences = $component->get('preferences');
        $preferences['approval']['requested']['mail'] = false;

        $component->set('preferences', $preferences)->call('save')->assertHasNoErrors();

        $this->assertFalse($this->user->refresh()->prefersChannel('approval.requested', 'mail'));
        $this->assertTrue($this->user->prefersChannel('approval.requested', 'in_app'));
    }
}

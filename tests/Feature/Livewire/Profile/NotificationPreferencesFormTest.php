<?php

namespace Tests\Feature\Livewire\Profile;

use App\Domain\Shared\Models\Team;
use App\Livewire\Profile\NotificationPreferencesForm;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class NotificationPreferencesFormTest extends TestCase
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

    public function test_crew_alert_types_are_labelled_and_can_be_switched_off(): void
    {
        $component = Livewire::actingAs($this->user)->test(NotificationPreferencesForm::class)
            ->assertSee('Crew execution failed')
            ->assertSee('Crew run stuck / paused')
            ->assertSeeHtml('wire:model="preferences.crew.execution.failed.mail"')
            ->assertSet('preferences.crew.execution.failed.mail', true);

        // The path the checkbox is bound to, as the browser sends it.
        $component->set('preferences.crew.execution.failed.mail', false)->call('save')->assertHasNoErrors();

        $this->assertFalse($this->user->refresh()->prefersChannel('crew.execution.failed', 'mail'));
        $this->assertTrue($this->user->prefersChannel('crew.execution.failed', 'in_app'));
    }

    public function test_stopped_project_notice_is_labelled_and_mail_can_be_switched_off(): void
    {
        $component = Livewire::actingAs($this->user)->test(NotificationPreferencesForm::class)
            ->assertSee('Project stopped after repeated failures')
            ->assertSeeHtml('wire:model="preferences.project.schedule.stopped.mail"')
            ->assertSet('preferences.project.schedule.stopped.mail', true);

        $component->set('preferences.project.schedule.stopped.mail', false)->call('save')->assertHasNoErrors();

        $this->assertFalse($this->user->refresh()->prefersChannel('project.schedule.stopped', 'mail'));
        $this->assertTrue($this->user->prefersChannel('project.schedule.stopped', 'in_app'));
    }
}

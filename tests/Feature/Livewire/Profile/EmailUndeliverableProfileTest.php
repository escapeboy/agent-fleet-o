<?php

namespace Tests\Feature\Livewire\Profile;

use App\Domain\Shared\Actions\MarkEmailUndeliverableAction;
use App\Domain\Shared\Models\Team;
use App\Livewire\Profile\NotificationPreferencesForm;
use App\Livewire\Profile\UpdateProfileInformationForm;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Symfony\Component\Mailer\Exception\UnexpectedResponseException;
use Tests\TestCase;

class EmailUndeliverableProfileTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();

        $this->user = User::factory()->create();
        $team = Team::factory()->create(['owner_id' => $this->user->id]);
        $this->user->update(['current_team_id' => $team->id]);
        $team->users()->attach($this->user, ['role' => 'owner']);
    }

    private function flag(): void
    {
        app(MarkEmailUndeliverableAction::class)->execute(
            $this->user,
            new UnexpectedResponseException('550 5.1.1 User unknown', 550),
        );
        $this->user->refresh();
    }

    public function test_profile_form_shows_rejected_notice_for_flagged_user(): void
    {
        $this->flag();

        Livewire::actingAs($this->user)
            ->test(UpdateProfileInformationForm::class)
            ->assertSee('rejected by the mail server')
            ->assertSee('SMTP 550')
            ->assertSeeHtml('aria-describedby="email-undeliverable-notice"');
    }

    public function test_profile_form_hides_notice_for_healthy_user(): void
    {
        Livewire::actingAs($this->user)
            ->test(UpdateProfileInformationForm::class)
            ->assertDontSee('rejected by the mail server');
    }

    public function test_notice_disappears_after_email_change(): void
    {
        $this->flag();

        Livewire::actingAs($this->user)
            ->test(UpdateProfileInformationForm::class)
            ->assertSee('rejected by the mail server')
            ->set('email', 'new-address@example.com')
            ->call('save')
            ->assertDispatched('profile-updated')
            ->assertDontSee('rejected by the mail server');

        $this->assertNull($this->user->fresh()->email_undeliverable_at);
    }

    public function test_notification_preferences_notice_clears_on_profile_updated_event(): void
    {
        $this->flag();

        $component = Livewire::actingAs($this->user)
            ->test(NotificationPreferencesForm::class)
            ->assertSee('Email notifications are paused');

        $this->user->update(['email' => 'new-address@example.com']);

        $component->dispatch('profile-updated')
            ->assertDontSee('Email notifications are paused');
    }

    public function test_notification_preferences_shows_email_paused_notice_for_flagged_user(): void
    {
        Livewire::actingAs($this->user)
            ->test(NotificationPreferencesForm::class)
            ->assertDontSee('Email notifications are paused');

        $this->flag();

        Livewire::actingAs($this->user)
            ->test(NotificationPreferencesForm::class)
            ->assertSee('Email notifications are paused');
    }
}

<?php

namespace Tests\Feature\Domain\Shared;

use App\Domain\Shared\Actions\MarkEmailUndeliverableAction;
use App\Domain\Shared\Models\Team;
use App\Domain\Shared\Models\UserNotification;
use App\Domain\Shared\Notifications\WelcomeNotification;
use App\Domain\Shared\Services\NotificationService;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use RuntimeException;
use Symfony\Component\Mailer\Envelope;
use Symfony\Component\Mailer\Exception\UnexpectedResponseException;
use Symfony\Component\Mailer\SentMessage;
use Symfony\Component\Mailer\Transport\TransportInterface;
use Symfony\Component\Mime\RawMessage;
use Tests\TestCase;

class EmailUndeliverableTest extends TestCase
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
    }

    /**
     * Route all mail through a transport that throws the given exception and
     * counts how often it was called.
     */
    private function useRejectingTransport(?\Throwable $failure): object
    {
        $transport = new class($failure) implements TransportInterface
        {
            public int $sends = 0;

            public function __construct(private readonly ?\Throwable $failure) {}

            public function send(RawMessage $message, ?Envelope $envelope = null): ?SentMessage
            {
                $this->sends++;

                if ($this->failure !== null) {
                    throw $this->failure;
                }

                return null;
            }

            public function __toString(): string
            {
                return 'rejecting://';
            }
        };

        Mail::extend('rejecting', fn () => $transport);
        config([
            'mail.mailers.rejecting' => ['transport' => 'rejecting'],
            'mail.default' => 'rejecting',
        ]);
        Mail::purge('rejecting');

        return $transport;
    }

    private function permanentRejection(): UnexpectedResponseException
    {
        return new UnexpectedResponseException('Expected response code "250/251/252" but got code "550", with message "550 5.1.1 User unknown".', 550);
    }

    public function test_permanent_rejection_flags_user_without_throwing(): void
    {
        $this->useRejectingTransport($this->permanentRejection());

        $this->user->notify(new WelcomeNotification($this->team));

        $this->user->refresh();
        $this->assertNotNull($this->user->email_undeliverable_at);
        $this->assertNotNull($this->user->email_undeliverable_reason);
        $this->assertStringContainsString('550', $this->user->email_undeliverable_reason);
        $this->assertStringNotContainsString('User unknown', $this->user->email_undeliverable_reason);
        $this->assertTrue($this->user->hasUndeliverableEmail());
    }

    public function test_flagged_user_gets_no_more_mail_but_still_gets_in_app_notifications(): void
    {
        $transport = $this->useRejectingTransport($this->permanentRejection());

        $this->user->notify(new WelcomeNotification($this->team));
        $this->user->refresh();
        $sendsAfterFirst = $transport->sends;
        $this->assertSame(1, $sendsAfterFirst);

        $this->user->notify(new WelcomeNotification($this->team));

        $this->assertSame($sendsAfterFirst, $transport->sends);
        $this->assertFalse($this->user->prefersChannel('experiment.stuck', 'mail'));
        $this->assertTrue($this->user->prefersChannel('experiment.stuck', 'in_app'));

        app(NotificationService::class)->notify(
            userId: (string) $this->user->id,
            teamId: (string) $this->team->id,
            type: 'experiment.stuck',
            title: 'Stuck',
            body: 'An experiment is stuck.',
        );

        $this->assertSame(1, UserNotification::where('user_id', $this->user->id)->count());
    }

    public function test_temporary_rejection_is_rethrown_and_does_not_flag(): void
    {
        $this->useRejectingTransport(new UnexpectedResponseException('Expected response code "250" but got code "450", with message "450 4.2.0 Mailbox busy".', 450));

        $thrown = null;
        try {
            $this->user->notify(new WelcomeNotification($this->team));
        } catch (\Throwable $e) {
            $thrown = $e;
        }

        $this->assertNotNull($thrown);
        $this->assertNull($this->user->refresh()->email_undeliverable_at);
    }

    public function test_changing_email_clears_the_flag(): void
    {
        app(MarkEmailUndeliverableAction::class)->execute($this->user, $this->permanentRejection());
        $this->user->refresh();
        $this->assertNotNull($this->user->email_undeliverable_at);

        $this->user->update(['name' => 'Someone Else']);
        $this->assertNotNull($this->user->refresh()->email_undeliverable_at);

        $this->user->update(['email' => 'new-address@example.com']);
        $this->user->refresh();
        $this->assertNull($this->user->email_undeliverable_at);
        $this->assertNull($this->user->email_undeliverable_reason);
    }

    public function test_action_claims_only_once_and_finds_wrapped_rejections(): void
    {
        $action = app(MarkEmailUndeliverableAction::class);

        $this->assertTrue($action->execute($this->user, $this->permanentRejection()));
        $this->assertFalse($action->execute($this->user, $this->permanentRejection()));

        $wrapped = new RuntimeException('Notification failed', 0, $this->permanentRejection());
        $this->assertTrue(MarkEmailUndeliverableAction::isPermanentRecipientRejection($wrapped));
        $this->assertFalse(MarkEmailUndeliverableAction::isPermanentRecipientRejection(new RuntimeException('550 5.1.1 User unknown', 550)));
        $this->assertFalse(MarkEmailUndeliverableAction::isPermanentRecipientRejection(
            new UnexpectedResponseException('451 4.7.1 Try again later', 451),
        ));
    }

    public function test_dashboard_shows_banner_only_for_flagged_user(): void
    {
        $this->withoutVite();
        $this->actingAs($this->user);

        $this->get(route('dashboard'))
            ->assertOk()
            ->assertDontSee('are being rejected by the mail server');

        app(MarkEmailUndeliverableAction::class)->execute($this->user, $this->permanentRejection());
        $this->user->refresh();
        $this->actingAs($this->user);

        $this->get(route('dashboard'))
            ->assertOk()
            ->assertSee('are being rejected by the mail server')
            ->assertSee($this->user->email);
    }
}

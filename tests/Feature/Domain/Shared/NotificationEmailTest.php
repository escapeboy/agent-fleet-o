<?php

namespace Tests\Feature\Domain\Shared;

use App\Domain\Shared\Models\Team;
use App\Domain\Shared\Models\UserNotification;
use App\Domain\Shared\Notifications\AlertEmailNotification;
use App\Domain\Shared\Services\NotificationService;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Notifications\SendQueuedNotifications;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Symfony\Component\Mailer\Envelope;
use Symfony\Component\Mailer\SentMessage;
use Symfony\Component\Mailer\Transport\TransportInterface;
use Symfony\Component\Mime\RawMessage;
use Tests\TestCase;

class NotificationEmailTest extends TestCase
{
    use RefreshDatabase;

    private const EMAIL_TYPES = [
        'approval.requested',
        'approval.escalated',
        'human_task.sla_breached',
        'budget.exceeded',
        'agent.budget.warning',
        'agent.run_cap.reached',
        'agent.risk.high',
        'usage.alert',
        'member.budget.warning',
        'experiment.budget.warning',
        'crew.execution.failed',
        'project.schedule.stopped',
    ];

    private User $user;

    private Team $team;

    protected function setUp(): void
    {
        parent::setUp();

        $this->user = User::factory()->create();
        $this->team = Team::factory()->create(['name' => 'Acme Team', 'owner_id' => $this->user->id]);
        $this->team->users()->attach($this->user, ['role' => 'owner']);
        $this->user->update(['current_team_id' => $this->team->id]);
    }

    private function send(string $type, ?User $user = null, string $body = 'Body', ?string $actionUrl = '/approvals'): ?UserNotification
    {
        return app(NotificationService::class)->notify(
            userId: ($user ?? $this->user)->id,
            teamId: $this->team->id,
            type: $type,
            title: 'Alert title',
            body: $body,
            actionUrl: $actionUrl,
        );
    }

    /**
     * @param  list<string>  $channels
     */
    private function prefer(string $type, array $channels, ?User $user = null): void
    {
        ($user ?? $this->user)->update(['notification_preferences' => [$type => $channels]]);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function emailTypes(): array
    {
        return array_combine(self::EMAIL_TYPES, array_map(fn (string $type) => [$type], self::EMAIL_TYPES));
    }

    #[DataProvider('emailTypes')]
    public function test_listed_type_sends_exactly_one_email_when_mail_is_preferred(string $type): void
    {
        Notification::fake();
        $this->prefer($type, ['in_app', 'mail']);

        $this->send($type);

        Notification::assertSentToTimes($this->user, AlertEmailNotification::class, 1);
    }

    #[DataProvider('emailTypes')]
    public function test_no_email_when_mail_is_switched_off(string $type): void
    {
        Notification::fake();
        $this->prefer($type, ['in_app']);

        $this->assertNotNull($this->send($type));

        Notification::assertNothingSent();
    }

    public function test_mail_only_preference_sends_email_without_in_app_row(): void
    {
        Notification::fake();
        $this->prefer('budget.exceeded', ['mail']);

        $this->assertNull($this->send('budget.exceeded'));

        Notification::assertSentToTimes($this->user, AlertEmailNotification::class, 1);
        $this->assertSame(0, UserNotification::withoutGlobalScopes()->count());
    }

    public function test_types_outside_the_list_send_no_email(): void
    {
        Notification::fake();
        $types = [
            'experiment.stuck', 'project.run.failed', 'project.budget.warning', 'provider_key.rejected',
            'api_token.expiring', 'weekly.digest', 'system.deploy', 'crew.stuck', 'something.unknown',
        ];
        $this->user->update(['notification_preferences' => array_fill_keys($types, ['in_app', 'mail'])]);

        foreach ($types as $type) {
            $this->send($type);
        }

        Notification::assertNothingSent();
    }

    public function test_no_email_for_undeliverable_address(): void
    {
        Notification::fake();
        $this->user->forceFill(['email_undeliverable_at' => now()])->save();

        $this->send('budget.exceeded');

        Notification::assertNothingSent();
    }

    public function test_no_email_for_user_outside_the_team(): void
    {
        Notification::fake();
        $outsider = User::factory()->create();

        $this->send('budget.exceeded', $outsider);

        Notification::assertNothingSent();
    }

    public function test_owner_without_membership_row_still_gets_email(): void
    {
        Notification::fake();
        $this->team->users()->detach($this->user);

        $this->send('budget.exceeded');

        Notification::assertSentToTimes($this->user, AlertEmailNotification::class, 1);
    }

    public function test_no_email_for_demo_team(): void
    {
        Notification::fake();
        Team::retrieved(fn (Team $team) => $team->setAttribute('is_demo', true));

        $this->assertNotNull($this->send('budget.exceeded'));

        Notification::assertNothingSent();
    }

    public function test_eleventh_email_of_a_type_within_an_hour_is_skipped(): void
    {
        Notification::fake();

        for ($i = 0; $i < 11; $i++) {
            $this->assertNotNull($this->send('budget.exceeded'));
        }

        Notification::assertSentToTimes($this->user, AlertEmailNotification::class, 10);
        $this->assertSame(11, UserNotification::withoutGlobalScopes()->count());

        // Another type and another user have their own limits.
        $other = User::factory()->create();
        $this->team->users()->attach($other, ['role' => 'member']);
        $this->send('usage.alert');
        $this->send('budget.exceeded', $other);

        Notification::assertSentToTimes($this->user, AlertEmailNotification::class, 11);
        Notification::assertSentToTimes($other, AlertEmailNotification::class, 1);

        $this->travel(61)->minutes();
        $this->send('budget.exceeded');

        Notification::assertSentToTimes($this->user, AlertEmailNotification::class, 12);
    }

    public function test_email_is_queued_as_one_mail_only_job(): void
    {
        Queue::fake();
        $this->prefer('budget.exceeded', ['in_app', 'mail']);

        $this->send('budget.exceeded');

        Queue::assertPushed(SendQueuedNotifications::class, 1);
        Queue::assertPushed(SendQueuedNotifications::class, fn (SendQueuedNotifications $job) => $job->notification instanceof AlertEmailNotification
            && $job->channels === ['mail']);
    }

    public function test_mail_failure_is_logged_and_does_not_escape(): void
    {
        $transport = new class implements TransportInterface
        {
            public function send(RawMessage $message, ?Envelope $envelope = null): ?SentMessage
            {
                throw new RuntimeException('mail down');
            }

            public function __toString(): string
            {
                return 'failing://';
            }
        };
        Mail::extend('failing', fn () => $transport);
        config(['mail.mailers.failing' => ['transport' => 'failing'], 'mail.default' => 'failing']);
        Mail::purge('failing');
        $log = Log::spy();
        $this->prefer('budget.exceeded', ['in_app', 'mail']);

        $this->assertNotNull($this->send('budget.exceeded'));

        $log->shouldHaveReceived('warning')->withArgs(
            fn (string $message, array $context = []) => ($context['type'] ?? null) === 'budget.exceeded'
                && ($context['user_id'] ?? null) === $this->user->id
                && ($context['error'] ?? null) === 'mail down',
        );
    }

    private function render(string $body, ?string $actionUrl): string
    {
        $notification = new AlertEmailNotification('budget.exceeded', 'Budget hit', $body, $actionUrl, 'Acme Team');

        return (string) $notification->toMail($this->user)->render();
    }

    public function test_rendered_email_contains_content_and_links(): void
    {
        $html = $this->render('Spending stopped.', '/approvals');

        $this->assertStringContainsString('Budget hit', $html);
        $this->assertStringContainsString('Spending stopped.', $html);
        $this->assertStringContainsString('Acme Team', $html);
        $this->assertStringContainsString('href="'.url('/approvals').'"', $html);
        $this->assertStringContainsString('href="'.route('notifications.preferences').'"', $html);
    }

    public function test_rendered_email_does_not_interpret_html_or_markdown_in_the_body(): void
    {
        $html = $this->render("See [here](https://evil.example/x)\n\n![i](https://evil.example/i.png)\n\n<a href=\"https://evil.example/y\">y</a>", null);

        $this->assertStringContainsString('[here](https://evil.example/x)', $html);
        $this->assertDoesNotMatchRegularExpression('#<(a|img)\b[^>]*evil\.example#', $html);
    }

    public function test_action_link_stays_on_the_application_host(): void
    {
        foreach (['https://evil.example/x', '//evil.example/x', 'https://evil.example\\@localhost/x', 'javascript:alert(1)', null] as $url) {
            $mail = (new AlertEmailNotification('budget.exceeded', 'T', 'B', $url, 'Acme'))->toMail($this->user);

            $this->assertSame(route('notifications.index'), $mail->viewData['actionUrl'], (string) $url);
        }

        $mail = (new AlertEmailNotification('budget.exceeded', 'T', 'B', url('/agents/1'), 'Acme'))->toMail($this->user);

        $this->assertSame(url('/agents/1'), $mail->viewData['actionUrl']);
    }
}

<?php

namespace App\Domain\Shared\Notifications;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Str;

/**
 * Generic email for an alert raised through NotificationService. It holds
 * strings only and is mail-only, so the queued job stays a mail-only
 * SendQueuedNotifications.
 */
class AlertEmailNotification extends Notification implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    /** @var list<int> */
    public array $backoff = [60, 300];

    public function __construct(
        public readonly string $type,
        public readonly string $title,
        public readonly string $body,
        public readonly ?string $actionUrl,
        public readonly string $teamName,
    ) {}

    /**
     * @return list<string>
     */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        return (new MailMessage)
            ->subject(Str::limit(Str::squish($this->title), 150))
            ->markdown('emails.notification-alert', [
                // Squished so that no blank line ends the raw HTML blocks of the view.
                'title' => Str::squish($this->title),
                'body' => Str::squish($this->body),
                'teamName' => Str::squish($this->teamName),
                'actionUrl' => $this->resolveActionUrl(),
            ]);
    }

    /**
     * Only links to this application are followed; anything else goes to the inbox.
     */
    private function resolveActionUrl(): string
    {
        $url = $this->actionUrl;

        // Browsers read '\' as '/', which can change the host of a URL.
        if ($url !== null && ! preg_match('/[\s\\\\]/', $url)) {
            if (str_starts_with($url, '/') && ! str_starts_with($url, '//')) {
                return url($url);
            }

            if (preg_match('#^https?://#i', $url)
                && parse_url($url, PHP_URL_USER) === null
                && parse_url($url, PHP_URL_HOST) === parse_url(url('/'), PHP_URL_HOST)) {
                return $url;
            }
        }

        return route('notifications.index');
    }
}

<?php

namespace App\Domain\Shared\Notifications;

use App\Domain\Shared\Models\TeamProviderCredential;
use App\Infrastructure\AI\Exceptions\ProviderKeyRejectedException;
use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

class ProviderKeyRejectedNotification extends Notification
{
    use Queueable;

    public function __construct(
        public readonly TeamProviderCredential $credential,
    ) {}

    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        // No key material here, not even the masked key.
        $provider = ProviderKeyRejectedException::label((string) $this->credential->getAttribute('provider'));

        return (new MailMessage)
            ->subject("Action required: your {$provider} API key was rejected")
            ->greeting('Action required')
            ->line("{$provider} rejected your team's API key (HTTP 401). The key may have been revoked, rotated or mistyped.")
            ->line("Agent runs that use {$provider} will fail until the key is replaced.")
            ->action('Replace key', route('team.settings'))
            ->line('Open Team Settings › AI Provider Keys and save a new key.');
    }
}

<?php

namespace App\Domain\Shared\Notifications;

use DateTimeInterface;
use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

class ApiTokenExpiringNotification extends Notification
{
    use Queueable;

    /**
     * Only the token's name and expiry are kept here, never any token material.
     */
    public function __construct(
        public readonly string $tokenName,
        public readonly DateTimeInterface $expiresAt,
    ) {}

    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $date = $this->expiresAt->format('M j, Y');

        return (new MailMessage)
            ->subject("Your API token \"{$this->tokenName}\" expires on {$date}")
            ->greeting('Your API token expires soon')
            ->line("Your API token \"{$this->tokenName}\" expires on {$date}. Requests that use it will fail after that.")
            ->line('Rotate it to get a new token with the same name, abilities and lifetime.')
            ->action('Rotate token', route('team.settings'))
            ->line('You can also rotate it with POST /api/v1/team/tokens/{id}/rotate or the MCP tool api_token_manage (action "rotate").');
    }
}

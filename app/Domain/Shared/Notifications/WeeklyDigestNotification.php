<?php

namespace App\Domain\Shared\Notifications;

use App\Domain\Shared\Models\Team;
use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

class WeeklyDigestNotification extends Notification
{
    use Queueable;

    public function __construct(
        public readonly Team $team,
        public readonly int $experimentsCreated,
        public readonly int $experimentsCompleted,
        public readonly int $outboundSent,
        public readonly int $signalsIngested,
        public readonly int $budgetSpentCredits,
        public readonly ?string $executiveBrief = null,
    ) {}

    public function via(object $notifiable): array
    {
        return $notifiable->prefersChannel('weekly.digest', 'mail') ? ['mail'] : [];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $budgetFormatted = '$'.number_format($this->budgetSpentCredits * (float) config('llm_pricing.credit_value_usd', 0.001), 2);

        $mail = (new MailMessage)
            ->subject("Weekly Digest — {$this->team->name}")
            ->greeting('Your week in review');

        if ($this->executiveBrief) {
            $mail->line($this->executiveBrief)
                ->line('---');
        }

        $mail->line("Here's what happened on **{$this->team->name}** in the last 7 days:")
            ->line("- **{$this->experimentsCreated}** experiments created")
            ->line("- **{$this->experimentsCompleted}** experiments completed")
            ->line("- **{$this->signalsIngested}** signals ingested")
            ->line("- **{$this->outboundSent}** outbound messages sent")
            ->line("- **{$budgetFormatted}** spent on AI calls")
            ->action('View Dashboard', url('/dashboard'));

        return $mail;
    }
}

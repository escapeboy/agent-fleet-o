<?php

namespace App\Infrastructure\Mail;

use App\Domain\Email\Services\EmailThemeResolver;
use App\Domain\Shared\Actions\MarkEmailUndeliverableAction;
use App\Domain\Shared\Models\Team;
use App\Models\User;
use Illuminate\Mail\Markdown;
use Illuminate\Notifications\Channels\MailChannel;
use Illuminate\Notifications\Notification;
use Throwable;

class TeamAwareMailChannel extends MailChannel
{
    /**
     * Send the notification. A permanent recipient rejection (SMTP 550/551/553,
     * 5.1.x) flags the user's address instead of failing: retrying can't help
     * and it is not a FleetQ defect. Everything else is rethrown unchanged.
     */
    public function send($notifiable, Notification $notification)
    {
        try {
            return parent::send($notifiable, $notification);
        } catch (Throwable $e) {
            if ($notifiable instanceof User && MarkEmailUndeliverableAction::isPermanentRecipientRejection($e)) {
                app(MarkEmailUndeliverableAction::class)->execute($notifiable, $e);

                return null;
            }

            throw $e;
        }
    }

    protected function markdownRenderer($message): Markdown
    {
        // If the notification explicitly sets a theme, honour it
        if (! empty($message->theme)) {
            return $this->markdown->theme($message->theme);
        }

        /** @var EmailThemeResolver $resolver */
        $resolver = app(EmailThemeResolver::class);

        // Resolve team from container binding (web) or notifiable (queued)
        $team = null;
        try {
            $team = app('current.team');
            if (! $team instanceof Team) {
                $team = null;
            }
        } catch (Throwable) {
            // Not bound in this context
        }

        $emailTheme = $team
            ? $resolver->resolveForTeam($team)
            : null;

        if ($emailTheme) {
            // Share theme variables with the mail views
            $this->markdown->view()->share('emailTheme', $emailTheme);
        }

        return $this->markdown->theme('mail.html.themes.fleetq');
    }
}

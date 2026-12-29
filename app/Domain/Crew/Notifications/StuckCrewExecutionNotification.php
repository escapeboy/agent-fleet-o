<?php

namespace App\Domain\Crew\Notifications;

use App\Domain\Crew\Models\CrewExecution;
use App\Domain\Crew\Models\CrewTaskExecution;
use App\Models\User;
use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Str;

class StuckCrewExecutionNotification extends Notification
{
    use Queueable;

    /**
     * @param  string|null  $stalledStep  The step whose job failed; null for a stuck running task.
     */
    public function __construct(
        public readonly CrewExecution $execution,
        public readonly ?CrewTaskExecution $task,
        public readonly int $recoveryAttempts,
        public readonly string $stuckDuration,
        public readonly ?string $stalledStep = null,
    ) {}

    /** Email only: the in-app and push alerts go through NotificationService. */
    public function via(object $notifiable): array
    {
        return $notifiable instanceof User && $notifiable->prefersChannel('crew.stuck', 'mail')
            ? ['mail']
            : [];
    }

    /** Title of the in-app and push alert; fits the title column. */
    public function title(): string
    {
        $title = $this->stalledStep === null
            ? "Crew run paused: {$this->task?->title}"
            : "Crew run paused: {$this->stalledStep} failed";

        return Str::limit($title, 250);
    }

    /** Body of the in-app and push alert. */
    public function body(): string
    {
        $cause = $this->stalledStep === null
            ? "Worker stopped responding for {$this->stuckDuration}."
            : "The {$this->stalledStep} step failed {$this->stuckDuration} ago.";

        return "{$cause} Paused after {$this->recoveryAttempts} recovery attempt(s); resume it manually.";
    }

    public function toMail(object $notifiable): MailMessage
    {
        $subject = $this->stalledStep === null
            ? "Crew run paused — task \"{$this->task?->title}\" stuck"
            : "Crew run paused — {$this->stalledStep} failed";
        $cause = $this->stalledStep === null
            ? "Task \"{$this->task?->title}\" stopped responding for {$this->stuckDuration}."
            : "The {$this->stalledStep} step{$this->taskSuffix()} failed {$this->stuckDuration} ago.";

        return (new MailMessage)
            ->error()
            ->subject($subject)
            ->line($cause)
            ->line("The crew run was paused after {$this->recoveryAttempts} recovery attempt(s).")
            ->line('Resume the run manually to continue.')
            ->action('View Crew', route('crews.show', $this->execution->crew_id));
    }

    public function toArray(object $notifiable): array
    {
        $cause = $this->stalledStep === null
            ? "task \"{$this->task?->title}\" stopped responding"
            : "the {$this->stalledStep} step{$this->taskSuffix()} failed";

        return [
            'type' => 'crew.stuck',
            'crew_execution_id' => $this->execution->id,
            'crew_id' => $this->execution->crew_id,
            'task_id' => $this->task?->id,
            'task_title' => $this->task?->title,
            'recovery_attempts' => $this->recoveryAttempts,
            'stuck_duration' => $this->stuckDuration,
            'message' => "Crew run paused after {$this->recoveryAttempts} recovery attempts: {$cause}",
            ...($this->stalledStep === null ? [] : ['stalled_step' => $this->stalledStep]),
        ];
    }

    private function taskSuffix(): string
    {
        return $this->task === null ? '' : " for task \"{$this->task->title}\"";
    }
}

<?php

namespace App\Infrastructure\AI\LoopDetection\Listeners;

use App\Domain\Agent\Models\AiRun;
use App\Domain\Experiment\Actions\KillExperimentAction;
use App\Domain\Experiment\Actions\PauseExperimentAction;
use App\Domain\Experiment\Enums\ExperimentStatus;
use App\Domain\Experiment\Models\Experiment;
use App\Domain\Shared\Services\NotificationService;
use App\Infrastructure\AI\LoopDetection\Events\AgentLoopDetected;
use App\Infrastructure\AI\LoopDetection\LoopSignal;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Sentry\Severity;

/**
 * Trips the runaway-agent circuit breaker. Mirrors PauseOnBudgetExceeded:
 * pause (default) or kill the parent experiment, alert the team, and record a
 * Sentry security event. 'alert' mode observes without stopping execution.
 */
class HandleAgentLoop
{
    public function __construct(
        private readonly PauseExperimentAction $pause,
        private readonly KillExperimentAction $kill,
        private readonly NotificationService $notifications,
    ) {}

    public function handle(AgentLoopDetected $event): void
    {
        $run = $event->run;
        $signal = $event->signal;
        $action = (string) config('loop_detection.on_trip', 'pause');

        Log::warning('LoopDetection: agent loop detected', [
            'ai_run_id' => $run->id,
            'experiment_id' => $run->experiment_id,
            'team_id' => $run->team_id,
            'type' => $signal->type->value,
            'reason' => $signal->reason,
            'on_trip' => $action,
        ]);

        $this->captureSecurityEvent($run, $signal);

        // No experiment to stop, or observe-only mode: alert and return.
        if ($action === 'alert' || ! $run->experiment_id) {
            $this->notify($run, $signal, paused: false);

            return;
        }

        $experiment = Experiment::find($run->experiment_id);

        if (! $experiment || $experiment->status->isTerminal() || $experiment->status === ExperimentStatus::Paused) {
            return;
        }

        try {
            $reason = sprintf('Auto-%s: agent loop (%s) — %s', $action === 'kill' ? 'killed' : 'paused', $signal->type->value, $signal->reason);

            if ($action === 'kill') {
                $this->kill->execute(experiment: $experiment, reason: $reason);
            } else {
                $this->pause->execute(experiment: $experiment, reason: $reason);
            }

            $this->notify($run, $signal, paused: true);
        } catch (\Throwable $e) {
            Log::error('LoopDetection: failed to '.$action.' experiment', [
                'experiment_id' => $experiment->id,
                'error' => $e->getMessage(),
                'exception' => $e,
            ]);
        }
    }

    private function notify(AiRun $run, LoopSignal $signal, bool $paused): void
    {
        if (! $run->team_id) {
            return;
        }

        $verb = $paused ? 'stopped' : 'flagged';

        $hint = $signal->type->hint();
        $body = sprintf('A runaway agent loop (%s) was %s: %s', $signal->type->value, $verb, $signal->reason);
        if ($hint !== '') {
            $body .= '. How to fix: '.$hint;
        }

        $actionUrl = $run->experiment_id
            ? '/experiments/'.$run->experiment_id
            : ($run->agent_id ? '/agents/'.$run->agent_id : null);

        $this->notifications->notifyTeam(
            teamId: $run->team_id,
            type: 'loop.detected',
            title: 'Agent Loop Detected',
            body: $body,
            actionUrl: $actionUrl,
            data: [
                'ai_run_id' => $run->id,
                'experiment_id' => $run->experiment_id,
                'agent_id' => $run->agent_id,
                'signal_type' => $signal->type->value,
                'reason' => $signal->reason,
                'hint' => $hint,
            ],
        );
    }

    private function captureSecurityEvent(AiRun $run, LoopSignal $signal): void
    {
        if (! app()->bound('sentry')) {
            return;
        }

        try {
            $key = $this->sentryDedupeKey($run, $signal);

            // Report once per loop context and signal type within the TTL window.
            if ($key !== null && ! Cache::add($key, true, max(60, (int) config('loop_detection.ttl_seconds', 1800)))) {
                return;
            }

            $this->sendToSentry('agent_loop_detected: '.$signal->type->value.' — '.$signal->reason);
        } catch (\Throwable) {
            // Best-effort telemetry; never let it break the trip handler.
        }
    }

    private function sentryDedupeKey(AiRun $run, LoopSignal $signal): ?string
    {
        if ($run->experiment_id) {
            $context = 'exp:'.$run->experiment_id;
        } elseif ($run->agent_id) {
            $context = 'agent:'.$run->agent_id.':team:'.($run->team_id ?: 'none');
        } elseif ($run->team_id) {
            $context = 'team:'.$run->team_id;
        } else {
            return null;
        }

        return 'loop_detection:sentry:'.$context.':'.$signal->type->value;
    }

    protected function sendToSentry(string $message): void
    {
        \Sentry\captureMessage($message, Severity::warning());
    }
}

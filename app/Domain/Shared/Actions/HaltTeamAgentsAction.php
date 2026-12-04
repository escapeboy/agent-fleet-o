<?php

namespace App\Domain\Shared\Actions;

use App\Domain\Audit\Models\AuditEntry;
use App\Domain\Audit\Services\OcsfMapper;
use App\Domain\Crew\Enums\CrewExecutionStatus;
use App\Domain\Crew\Models\CrewExecution;
use App\Domain\Experiment\Actions\PauseExperimentAction;
use App\Domain\Experiment\Enums\ExperimentStatus;
use App\Domain\Experiment\Models\Experiment;
use App\Domain\Experiment\States\ExperimentTransitionMap;
use App\Domain\Shared\Models\Team;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;

/**
 * Team-wide emergency stop: sets the halt flag, pauses every running experiment
 * and active crew execution of the team and writes an audit entry.
 */
class HaltTeamAgentsAction
{
    public const AUDIT_EVENT = 'team.agents_halted';

    public const PAUSE_REASON = 'Team emergency stop';

    public function __construct(
        private readonly PauseExperimentAction $pauseExperiment,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function execute(Team $team, ?User $actor = null, ?string $reason = null): array
    {
        return DB::transaction(function () use ($team, $actor, $reason) {
            $locked = Team::withoutGlobalScopes()->lockForUpdate()->findOrFail($team->id);

            if ($locked->isAgentsHalted()) {
                return ['already_halted' => true];
            }

            $locked->update([
                'agents_halted_at' => now(),
                'agents_halted_by_user_id' => $actor?->id,
            ]);

            $pausedExperimentIds = $this->pauseExperiments($team->id, $actor);
            $pausedCrewExecutionIds = $this->pauseCrewExecutions($team->id);

            $ocsf = OcsfMapper::classify(self::AUDIT_EVENT);
            AuditEntry::create([
                'team_id' => $team->id,
                'user_id' => $actor?->id,
                'event' => self::AUDIT_EVENT,
                'ocsf_class_uid' => $ocsf['class_uid'],
                'ocsf_severity_id' => $ocsf['severity_id'],
                'subject_type' => 'team',
                'subject_id' => $team->id,
                'properties' => [
                    'reason' => $reason,
                    'paused_experiment_ids' => $pausedExperimentIds,
                    'paused_crew_execution_ids' => $pausedCrewExecutionIds,
                ],
                'created_at' => now(),
            ]);

            $team->setRawAttributes($locked->getAttributes(), true);

            return [
                'already_halted' => false,
                'paused_experiments' => count($pausedExperimentIds),
                'paused_crew_executions' => count($pausedCrewExecutionIds),
                'paused_experiment_ids' => $pausedExperimentIds,
                'paused_crew_execution_ids' => $pausedCrewExecutionIds,
            ];
        });
    }

    /**
     * Adds a crew execution paused while the team is halted (by CheckKillSwitch) to
     * the latest halt audit entry, so resume restarts it.
     */
    public static function recordPausedCrewExecution(string $teamId, string $crewExecutionId): void
    {
        self::appendToLatestHaltEntry($teamId, 'paused_crew_execution_ids', $crewExecutionId);
    }

    /**
     * Records a crew task whose QA job CheckKillSwitch skipped while the team was
     * halted, so resume queues the QA job again (the task would otherwise stay
     * Completed and the crew would wait for it forever).
     */
    public static function recordSkippedValidation(string $teamId, string $taskExecutionId): void
    {
        self::appendToLatestHaltEntry($teamId, 'skipped_validation_task_ids', $taskExecutionId);
    }

    private static function appendToLatestHaltEntry(string $teamId, string $key, string $id): void
    {
        DB::transaction(function () use ($teamId, $key, $id) {
            $entry = AuditEntry::withoutGlobalScopes()
                ->where('team_id', $teamId)
                ->where('event', self::AUDIT_EVENT)
                ->orderByDesc('created_at')
                ->orderByDesc('id')
                ->lockForUpdate()
                ->first();

            if (! $entry) {
                return;
            }

            /** @var mixed $raw (cast to array on the model; PHPStan reads the json column as string) */
            $raw = $entry->getAttribute('properties');
            $properties = is_array($raw) ? $raw : [];
            $ids = $properties[$key] ?? [];
            $ids = is_array($ids) ? $ids : [];

            if (in_array($id, $ids, true)) {
                return;
            }

            $ids[] = $id;
            $properties[$key] = $ids;
            $entry->update(['properties' => $properties]);
        });
    }

    /**
     * @return list<string>
     */
    private function pauseExperiments(string $teamId, ?User $actor): array
    {
        $pausable = array_values(array_map(
            fn (ExperimentStatus $status) => $status->value,
            array_filter(
                ExperimentStatus::cases(),
                fn (ExperimentStatus $status) => $status !== ExperimentStatus::Draft
                    && ExperimentTransitionMap::canTransition($status, ExperimentStatus::Paused),
            ),
        ));

        $ids = [];

        $experiments = Experiment::withoutGlobalScopes()
            ->where('team_id', $teamId)
            ->whereIn('status', $pausable)
            ->get();

        foreach ($experiments as $experiment) {
            try {
                DB::transaction(fn () => $this->pauseExperiment->execute($experiment, $actor?->id, self::PAUSE_REASON));
                $ids[] = (string) $experiment->id;
            } catch (InvalidArgumentException $e) {
                Log::warning('HaltTeamAgentsAction: could not pause experiment', [
                    'experiment_id' => $experiment->id,
                    'error' => $e->getMessage(),
                ]);
            }
        }

        return $ids;
    }

    /**
     * @return list<string>
     */
    private function pauseCrewExecutions(string $teamId): array
    {
        $ids = [];

        $executions = CrewExecution::withoutGlobalScopes()
            ->where('team_id', $teamId)
            ->whereIn('status', [CrewExecutionStatus::Planning->value, CrewExecutionStatus::Executing->value])
            ->get();

        foreach ($executions as $execution) {
            $execution->update(['status' => CrewExecutionStatus::Paused]);
            $ids[] = (string) $execution->id;
        }

        return $ids;
    }
}

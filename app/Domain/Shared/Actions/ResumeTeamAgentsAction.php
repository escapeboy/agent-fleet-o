<?php

namespace App\Domain\Shared\Actions;

use App\Domain\Audit\Models\AuditEntry;
use App\Domain\Audit\Services\OcsfMapper;
use App\Domain\Crew\Enums\CrewExecutionStatus;
use App\Domain\Crew\Jobs\ExecuteCrewJob;
use App\Domain\Crew\Models\CrewExecution;
use App\Domain\Experiment\Actions\ResumeExperimentAction;
use App\Domain\Experiment\Enums\ExperimentStatus;
use App\Domain\Experiment\Models\Experiment;
use App\Domain\Shared\Models\Team;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;

/**
 * Ends a team-wide emergency stop: clears the halt flag and resumes the experiments
 * and crew executions that the halt paused (recorded in the latest halt audit entry).
 * Runs a person paused by hand before the halt stay paused.
 */
class ResumeTeamAgentsAction
{
    public const AUDIT_EVENT = 'team.agents_resumed';

    public function __construct(
        private readonly ResumeExperimentAction $resumeExperiment,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function execute(Team $team, ?User $actor = null): array
    {
        $cleared = DB::transaction(function () use ($team) {
            $locked = Team::withoutGlobalScopes()->lockForUpdate()->findOrFail($team->id);

            if (! $locked->isAgentsHalted()) {
                return false;
            }

            $locked->update([
                'agents_halted_at' => null,
                'agents_halted_by_user_id' => null,
            ]);

            $team->setRawAttributes($locked->getAttributes(), true);

            return true;
        });

        if (! $cleared) {
            return ['was_halted' => false];
        }

        $haltEntry = AuditEntry::withoutGlobalScopes()
            ->where('team_id', $team->id)
            ->where('event', HaltTeamAgentsAction::AUDIT_EVENT)
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->first();

        /** @var mixed $raw (cast to array on the model; PHPStan reads the json column as string) */
        $raw = $haltEntry?->getAttribute('properties');
        $properties = is_array($raw) ? $raw : [];
        $experimentIds = $this->ids($properties['paused_experiment_ids'] ?? []);
        $crewExecutionIds = $this->ids($properties['paused_crew_execution_ids'] ?? []);

        $resumedExperimentIds = $this->resumeExperiments($team->id, $experimentIds, $actor);
        $resumedCrewExecutionIds = $this->resumeCrewExecutions($team->id, $crewExecutionIds);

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
                'resumed_experiments' => count($resumedExperimentIds),
                'resumed_crew_executions' => count($resumedCrewExecutionIds),
                'resumed_experiment_ids' => $resumedExperimentIds,
                'resumed_crew_execution_ids' => $resumedCrewExecutionIds,
            ],
            'created_at' => now(),
        ]);

        return [
            'was_halted' => true,
            'resumed_experiments' => count($resumedExperimentIds),
            'resumed_crew_executions' => count($resumedCrewExecutionIds),
            'resumed_experiment_ids' => $resumedExperimentIds,
            'resumed_crew_execution_ids' => $resumedCrewExecutionIds,
        ];
    }

    /**
     * @param  list<string>  $ids
     * @return list<string>
     */
    private function resumeExperiments(string $teamId, array $ids, ?User $actor): array
    {
        if ($ids === []) {
            return [];
        }

        $resumed = [];

        $experiments = Experiment::withoutGlobalScopes()
            ->where('team_id', $teamId)
            ->whereIn('id', $ids)
            ->where('status', ExperimentStatus::Paused->value)
            ->whereNotNull('paused_from_status')
            ->get();

        foreach ($experiments as $experiment) {
            try {
                $this->resumeExperiment->execute($experiment, $actor?->id);
                $resumed[] = (string) $experiment->id;
            } catch (InvalidArgumentException $e) {
                Log::warning('ResumeTeamAgentsAction: could not resume experiment', [
                    'experiment_id' => $experiment->id,
                    'error' => $e->getMessage(),
                ]);
            }
        }

        return $resumed;
    }

    /**
     * @param  list<string>  $ids
     * @return list<string>
     */
    private function resumeCrewExecutions(string $teamId, array $ids): array
    {
        if ($ids === []) {
            return [];
        }

        $resumed = [];

        $executions = CrewExecution::withoutGlobalScopes()
            ->where('team_id', $teamId)
            ->whereIn('id', $ids)
            ->where('status', CrewExecutionStatus::Paused->value)
            ->get();

        foreach ($executions as $execution) {
            $execution->update(['status' => CrewExecutionStatus::Executing]);
            ExecuteCrewJob::dispatch($execution->id, $teamId, resume: true);
            $resumed[] = (string) $execution->id;
        }

        return $resumed;
    }

    /**
     * @return list<string>
     */
    private function ids(mixed $value): array
    {
        if (! is_array($value)) {
            return [];
        }

        return array_values(array_map('strval', array_filter($value, 'is_string')));
    }
}

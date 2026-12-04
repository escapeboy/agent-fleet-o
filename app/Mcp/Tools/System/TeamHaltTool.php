<?php

namespace App\Mcp\Tools\System;

use App\Domain\Shared\Actions\HaltTeamAgentsAction;
use App\Domain\Shared\Actions\ResumeTeamAgentsAction;
use App\Domain\Shared\Models\Team;
use App\Mcp\Attributes\AssistantTool;
use App\Mcp\Concerns\HasStructuredErrors;
use App\Models\User;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;

#[IsDestructive]
#[AssistantTool('write')]
class TeamHaltTool extends Tool
{
    use HasStructuredErrors;

    protected string $name = 'team_halt';

    protected string $description = 'Team-wide emergency stop. status: show whether the team is halted. halt (owner/admin): pause every running experiment and active crew execution of the team and refuse their queued jobs until resumed. resume (owner/admin): clear the halt and resume the runs the halt paused.';

    public function schema(JsonSchema $schema): array
    {
        return [
            'sub_action' => $schema->string()
                ->description('status | halt | resume')
                ->enum(['status', 'halt', 'resume'])
                ->required(),
            'reason' => $schema->string()
                ->description('Optional reason for the halt, stored in the audit log.'),
        ];
    }

    public function handle(Request $request): Response
    {
        $subAction = $request->get('sub_action');

        if (! is_string($subAction) || ! in_array($subAction, ['status', 'halt', 'resume'], true)) {
            return $this->invalidArgumentError('sub_action must be one of: status, halt, resume');
        }

        /** @var User|null $user */
        $user = auth()->user();
        $teamId = (app()->bound('mcp.team_id') ? app('mcp.team_id') : null) ?? $user?->current_team_id;

        $team = $teamId ? Team::query()->find($teamId) : null;

        if (! $team) {
            return $this->permissionDeniedError('No current team.');
        }

        if ($subAction === 'status') {
            return $this->respond($team);
        }

        if (! $user || ! $team->memberRole($user)?->canManageTeam()) {
            return $this->permissionDeniedError('Only the team owner or an admin can halt or resume agents.');
        }

        if ($subAction === 'halt') {
            if ($team->isAgentsHalted()) {
                return $this->failedPreconditionError('Agents of this team are already halted.');
            }

            $reason = $request->get('reason');
            $result = app(HaltTeamAgentsAction::class)->execute($team, $user, is_string($reason) ? $reason : null);

            if ($result['already_halted'] ?? false) {
                return $this->failedPreconditionError('Agents of this team are already halted.');
            }

            return $this->respond($team->refresh(), [
                'paused_experiments' => $result['paused_experiments'],
                'paused_crew_executions' => $result['paused_crew_executions'],
            ]);
        }

        if (! $team->isAgentsHalted()) {
            return $this->failedPreconditionError('Agents of this team are not halted.');
        }

        $result = app(ResumeTeamAgentsAction::class)->execute($team, $user);

        if (! ($result['was_halted'] ?? false)) {
            return $this->failedPreconditionError('Agents of this team are not halted.');
        }

        return $this->respond($team->refresh(), [
            'resumed_experiments' => $result['resumed_experiments'],
            'resumed_crew_executions' => $result['resumed_crew_executions'],
        ]);
    }

    /**
     * @param  array<string, mixed>  $extra
     */
    private function respond(Team $team, array $extra = []): Response
    {
        return Response::text((string) json_encode([
            'halted' => $team->isAgentsHalted(),
            'halted_at' => $team->agents_halted_at?->toIso8601String(),
            'halted_by_user_id' => $team->agents_halted_by_user_id,
        ] + $extra));
    }
}

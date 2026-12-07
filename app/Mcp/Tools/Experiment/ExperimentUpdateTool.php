<?php

namespace App\Mcp\Tools\Experiment;

use App\Domain\Budget\Services\BudgetCapPermission;
use App\Domain\Experiment\Enums\ExperimentStatus;
use App\Domain\Experiment\Models\Experiment;
use App\Mcp\Attributes\AssistantTool;
use App\Mcp\Concerns\HasStructuredErrors;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;

#[IsDestructive]
#[AssistantTool('write')]
class ExperimentUpdateTool extends Tool
{
    use HasStructuredErrors;

    protected string $name = 'experiment_update';

    protected string $description = 'Update experiment properties (title, thesis, budget cap). Only allowed for experiments in editable states (Draft or Planning).';

    public function schema(JsonSchema $schema): array
    {
        return [
            'experiment_id' => $schema->string()->description('The experiment ID.')->required(),
            'title' => $schema->string()->description('New title for the experiment.'),
            'thesis' => $schema->string()->description('New thesis for the experiment.'),
            'budget_cap_credits' => $schema->integer()->description('New budget cap in credits. Owner/admin only.'),
        ];
    }

    public function handle(Request $request): Response
    {
        $teamId = (app()->bound('mcp.team_id') ? app('mcp.team_id') : null) ?? auth()->user()?->current_team_id;
        if (! $teamId) {
            return $this->permissionDeniedError('No current team.');
        }

        $experiment = Experiment::withoutGlobalScopes()->where('team_id', $teamId)->find($request->get('experiment_id'));
        if (! $experiment) {
            return $this->notFoundError('experiment');
        }

        $editableStates = [ExperimentStatus::Draft, ExperimentStatus::Planning];
        if (! in_array($experiment->status, $editableStates)) {
            return $this->failedPreconditionError('Experiment is not in an editable state. Current status: '.$experiment->status->value);
        }

        $updates = [];
        if ($request->get('title') !== null) {
            $updates['title'] = $request->get('title');
        }
        if ($request->get('thesis') !== null) {
            $updates['thesis'] = $request->get('thesis');
        }
        if ($request->get('budget_cap_credits') !== null) {
            $newCap = (int) $request->get('budget_cap_credits');
            // Spending limits: only the team owner or an admin may change them.
            if ($newCap !== $experiment->budget_cap_credits && ! BudgetCapPermission::canChange(auth()->user(), $teamId)) {
                return $this->permissionDeniedError(BudgetCapPermission::DENIED_MESSAGE);
            }
            $updates['budget_cap_credits'] = $newCap;
        }

        if (! empty($updates)) {
            $experiment->update($updates);
        }

        return Response::text(json_encode([
            'success' => true,
            'id' => $experiment->id,
            'title' => $experiment->title,
            'status' => $experiment->status->value,
            'budget_cap_credits' => $experiment->budget_cap_credits,
        ]));
    }
}

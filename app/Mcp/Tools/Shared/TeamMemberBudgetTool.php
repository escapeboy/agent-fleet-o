<?php

namespace App\Mcp\Tools\Shared;

use App\Domain\Budget\Services\MemberSpendLimit;
use App\Domain\Shared\Models\Team;
use App\Mcp\Attributes\AssistantTool;
use App\Mcp\Concerns\HasStructuredErrors;
use App\Models\GlobalSetting;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;

#[IsDestructive]
#[AssistantTool('write')]
// @mcp-cross-tenant team-self-lookup
class TeamMemberBudgetTool extends Tool
{
    use HasStructuredErrors;

    protected string $name = 'team_member_budget';

    protected string $description = 'Read or set a team member\'s monthly spend cap in credits. Returns the cap, spend this calendar month (agent runs the member started) , what remains, pct_used and alert_threshold_pct. The member and the team owners/admins are warned once per month when spend reaches the alert threshold. Omit monthly_budget_cap_credits to read only; pass 0 or null to clear the cap. Setting requires the owner or admin role.';

    public function schema(JsonSchema $schema): array
    {
        return [
            'user_id' => $schema->string()->description('The user ID of the team member.')->required(),
            'monthly_budget_cap_credits' => $schema->integer()->min(0)->description('Monthly cap in credits. 0 or null clears the cap. Omit to only read.'),
        ];
    }

    public function handle(Request $request): Response
    {
        $teamId = (app()->bound('mcp.team_id') ? app('mcp.team_id') : null) ?? auth()->user()?->current_team_id;
        if (! $teamId) {
            return $this->permissionDeniedError('No current team.');
        }

        $team = Team::withoutGlobalScopes()->find($teamId);
        if (! $team) {
            return $this->notFoundError('team');
        }

        $userId = (string) $request->get('user_id');
        if ($userId === '') {
            return $this->invalidArgumentError('user_id is required.');
        }

        if (! $team->users()->where('users.id', $userId)->exists()) {
            return $this->failedPreconditionError('User is not a member of this team.');
        }

        $limits = app(MemberSpendLimit::class);

        if (array_key_exists('monthly_budget_cap_credits', $request->all())) {
            $callerId = auth()->id();
            $isManager = $callerId !== null && $team->users()
                ->where('users.id', $callerId)
                ->wherePivotIn('role', ['owner', 'admin'])
                ->exists();
            if (! $isManager) {
                return $this->permissionDeniedError('Only the team owner or an admin can set a member spend cap.');
            }

            $raw = $request->get('monthly_budget_cap_credits');
            if ($raw !== null && (! is_numeric($raw) || (int) $raw < 0)) {
                return $this->invalidArgumentError('monthly_budget_cap_credits must be an integer >= 0.');
            }

            $limits->setCap((string) $team->id, $userId, $raw === null ? null : (int) $raw);
        }

        $cap = $limits->capFor((string) $team->id, $userId);
        $spent = $limits->monthToDateSpend((string) $team->id, $userId);

        return Response::text((string) json_encode([
            'user_id' => $userId,
            'monthly_budget_cap_credits' => $cap,
            'spent_this_month' => $spent,
            'remaining' => $cap === null ? null : max(0, $cap - $spent),
            'pct_used' => $cap === null ? null : round($spent / $cap * 100, 1),
            'alert_threshold_pct' => (float) GlobalSetting::get('budget_alert_threshold_pct', 80),
        ]));
    }
}

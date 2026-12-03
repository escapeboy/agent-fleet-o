<?php

namespace App\Mcp\Tools\Agent;

use App\Domain\Agent\Models\Agent;
use App\Mcp\Attributes\AssistantTool;
use App\Mcp\Concerns\HasStructuredErrors;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Str;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsIdempotent;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[IsReadOnly]
#[IsIdempotent]
#[AssistantTool('read')]
class AgentListTool extends Tool
{
    use HasStructuredErrors;

    protected string $name = 'agent_list';

    protected string $description = 'List AI agents with optional status, scope and owner_user_id filters. Returns id, name, role, provider, model, status, scope, owner_user_id.';

    public function schema(JsonSchema $schema): array
    {
        return [
            'status' => $schema->string()
                ->description('Filter by status: active, disabled')
                ->enum(['active', 'disabled']),
            'scope' => $schema->string()
                ->description('Filter by scope: team, personal')
                ->enum(['team', 'personal']),
            'owner_user_id' => $schema->string()
                ->description('Filter by owner: UUID of the team member responsible for the agent'),
            'limit' => $schema->integer()
                ->description('Max results to return (default 10, max 100)')
                ->default(10),
        ];
    }

    public function handle(Request $request): Response
    {
        $query = Agent::query()->orderBy('name');

        if ($status = $request->get('status')) {
            $query->where('status', $status);
        }

        if ($scope = $request->get('scope')) {
            $query->where('scope', $scope);
        }

        if ($ownerUserId = $request->get('owner_user_id')) {
            if (! is_string($ownerUserId) || ! Str::isUuid($ownerUserId)) {
                return $this->invalidArgumentError('owner_user_id must be a UUID.');
            }
            $query->where('owner_user_id', $ownerUserId);
        }

        $limit = min((int) ($request->get('limit', 10)), 100);

        $agents = $query->limit($limit)->get(['id', 'name', 'role', 'provider', 'model', 'status', 'scope', 'owner_user_id']);

        return Response::text(json_encode([
            'count' => $agents->count(),
            'agents' => $agents->map(fn ($a) => [
                'id' => $a->id,
                'name' => $a->name,
                'role' => $a->role,
                'provider' => $a->provider,
                'model' => $a->model,
                'status' => $a->status->value,
                'scope' => $a->scope?->value,
                'owner_user_id' => $a->owner_user_id,
            ])->toArray(),
        ]));
    }
}

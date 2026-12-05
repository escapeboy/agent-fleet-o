<?php

namespace App\Mcp\Tools\Shared;

use App\Domain\Shared\Services\DeploymentMode;
use App\Infrastructure\AI\Services\ClaudeCodeUsageMeter;
use App\Mcp\Concerns\HasStructuredErrors;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

/**
 * The last Claude Code rate_limit_event status per local agent and limit
 * window (5-hour, weekly, ...), read from ClaudeCodeUsageMeter. In cloud mode
 * only super-admins may read it, since the hosted Claude Code account is
 * shared across the platform.
 */
#[IsReadOnly]
class LocalAgentUsageGetTool extends Tool
{
    use HasStructuredErrors;

    protected string $name = 'local_agent_usage_get';

    protected string $description = 'Show how close each Claude Code local agent is to its usage limits: the last seen status per limit window (five_hour, seven_day, ...), when it resets, and utilization when reported. Optional agent_key filters to one agent.';

    public function schema(JsonSchema $schema): array
    {
        return [
            'agent_key' => $schema->string()->description('Local agent key, e.g. "claude-code". Omit for all agents.'),
        ];
    }

    public function handle(Request $request): Response
    {
        if (app(DeploymentMode::class)->isCloud() && ! auth()->user()?->is_super_admin) {
            return $this->permissionDeniedError('Access denied: super admin privileges required.');
        }

        $meter = app(ClaudeCodeUsageMeter::class);
        $agentKey = $request->get('agent_key');

        if (is_string($agentKey) && $agentKey !== '') {
            $windows = $meter->forAgent($agentKey);
            $usage = $windows !== [] ? [$agentKey => $windows] : [];
        } else {
            $usage = $meter->all();
        }

        $agents = [];
        foreach ($usage as $key => $windows) {
            $agents[$key] = array_values(array_map(fn (array $window): array => [
                'rate_limit_type' => $window['rate_limit_type'],
                'status' => $window['status'],
                'resets_at' => $window['resets_at'] !== null
                    ? CarbonImmutable::createFromTimestampUTC($window['resets_at'])->toIso8601String()
                    : null,
                'utilization' => $window['utilization'],
                'observed_at' => $window['observed_at'],
            ], $windows));
        }

        return Response::text(json_encode([
            'agents' => (object) $agents,
            'note' => 'Last rate_limit_event seen per Claude Code agent; values are as of observed_at.',
        ]));
    }
}

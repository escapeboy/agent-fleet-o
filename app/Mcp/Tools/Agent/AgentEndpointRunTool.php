<?php

namespace App\Mcp\Tools\Agent;

use App\Domain\Agent\Actions\ExecuteAgentAction;
use App\Domain\Agent\Models\Agent;
use App\Mcp\Concerns\HasStructuredErrors;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Str;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;

/**
 * The single `run_<agent-slug>` tool of a per-agent MCP endpoint.
 *
 * Built per agent by SingleAgentServer; never auto-discovered. Starts a normal
 * run through ExecuteAgentAction, so the disabled check, budget caps, member
 * spend cap, bridge availability and hooks all apply as on any other path.
 */
#[IsDestructive]
class AgentEndpointRunTool extends Tool
{
    use HasStructuredErrors;

    public function __construct(
        private readonly Agent $agent,
        private readonly ExecuteAgentAction $executor,
    ) {
        $this->name = self::toolNameFor($agent);
        $this->description = $agent->goal
            ?: ($agent->role ?: "Run the '{$agent->name}' agent.");
    }

    /**
     * `run_` plus the agent's slug (or name), snake-cased and limited to
     * [a-z0-9_], at most 64 characters.
     */
    public static function toolNameFor(Agent $agent): string
    {
        $base = (string) ($agent->slug ?: $agent->name);
        $words = trim((string) preg_replace('/[^A-Za-z0-9]+/', ' ', $base));
        $suffix = (string) preg_replace('/[^a-z0-9_]+/', '', Str::snake(Str::lower($words)));
        $suffix = trim((string) preg_replace('/_+/', '_', $suffix), '_');

        if ($suffix === '') {
            return 'run_agent';
        }

        return rtrim(Str::substr('run_'.$suffix, 0, 64), '_');
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'input' => $schema->string()
                ->description('The task or message for the agent.')
                ->required(),
            'context' => $schema->string()
                ->description('Optional extra context for the run.'),
        ];
    }

    public function handle(Request $request): Response
    {
        $input = trim((string) $request->get('input', ''));

        if ($input === '') {
            return $this->invalidArgumentError('The input field is required.', ['input' => ['The input field is required.']]);
        }

        $agent = Agent::withoutGlobalScopes()
            ->where('team_id', $this->agent->team_id)
            ->where('mcp_endpoint_enabled', true)
            ->whereNull('deleted_at')
            ->find($this->agent->id);

        if (! $agent instanceof Agent) {
            return $this->notFoundError('agent endpoint');
        }

        $runInput = ['task' => $input];
        $context = $request->get('context');
        if (is_string($context) && trim($context) !== '') {
            $runInput['context'] = $context;
        }

        $userId = auth()->id();
        $userId = $userId !== null ? (string) $userId : null;

        $result = $this->executor->execute(
            agent: $agent,
            input: $runInput,
            teamId: (string) $agent->team_id,
            userId: (string) ($userId ?? $agent->owner_user_id ?? ''),
            triggeredByUserId: $userId,
        );

        $execution = $result['execution'];
        $output = $result['output'] ?? null;

        if ($output === null
            || $execution->status === 'failed'
            || isset($execution->quality_details['degraded'])) {
            $reason = $execution->error_message ?: 'Task could not be completed.';

            return $this->failedPreconditionError("Agent run failed: {$reason} (execution {$execution->id})");
        }

        $text = is_array($output)
            ? (is_string($output['content'] ?? null) ? $output['content'] : (string) json_encode($output))
            : (string) $output;

        return Response::text($text);
    }
}

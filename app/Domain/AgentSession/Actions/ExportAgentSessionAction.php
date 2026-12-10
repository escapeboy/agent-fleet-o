<?php

namespace App\Domain\AgentSession\Actions;

use App\Domain\Agent\Models\Agent;
use App\Domain\Agent\Models\AgentExecution;
use App\Domain\AgentSession\Models\AgentSession;
use App\Domain\AgentSession\Models\AgentSessionEvent;
use App\Domain\Audit\Listeners\LogSafetyViolation;
use App\Domain\Audit\Models\AuditEntry;
use App\Domain\Tool\Services\ToolApprovalGate;
use App\Domain\Tool\Services\ToolInputGuard;
use App\Domain\Tool\Services\ToolOutputGuard;
use Carbon\CarbonInterface;

/**
 * Builds a single-document export of one AgentSession for review and
 * incident investigation: session metadata, the ordered event log, linked
 * agent executions and the guard/safety audit records for the session's agent
 * during the session window.
 *
 * Every query is scoped by the session's team explicitly (not via TeamScope)
 * so the action also works from queued and MCP contexts.
 */
class ExportAgentSessionAction
{
    public const FORMAT_VERSION = 1;

    public const MAX_EVENTS = 5000;

    public const MAX_EXECUTIONS = 500;

    public const MAX_GUARD_DECISIONS = 2000;

    public const GUARD_EVENTS = [
        ToolInputGuard::AUDIT_EVENT,
        ToolOutputGuard::AUDIT_EVENT,
        LogSafetyViolation::EVENT,
        ToolApprovalGate::AUDIT_EVENT_JUSTIFIED,
    ];

    /**
     * @return array<string, mixed>
     */
    public function execute(AgentSession $session): array
    {
        [$events, $eventsTruncated] = $this->events($session);
        [$executions, $executionsTruncated] = $this->executions($session);
        [$guardDecisions, $guardTruncated] = $this->guardDecisions($session);

        return [
            'format_version' => self::FORMAT_VERSION,
            'exported_at' => now()->toIso8601String(),
            'session' => $this->sessionBlock($session),
            'events' => $events,
            'executions' => $executions,
            'guard_decisions' => $guardDecisions,
            'limits' => [
                'max_events' => self::MAX_EVENTS,
                'events_truncated' => $eventsTruncated,
                'max_executions' => self::MAX_EXECUTIONS,
                'executions_truncated' => $executionsTruncated,
                'max_guard_decisions' => self::MAX_GUARD_DECISIONS,
                'guard_decisions_truncated' => $guardTruncated,
                'correlation_note' => 'Guard and safety audit records carry no session id. They are matched by the '
                    .'session agent and the session time window, so overlapping sessions of the same agent can share records.',
            ],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function sessionBlock(AgentSession $session): array
    {
        $agentName = null;
        if ($session->relationLoaded('agent')) {
            $agent = $session->getRelation('agent');
            $agentName = $agent instanceof Agent ? $agent->name : null;
        }

        return [
            'id' => $session->id,
            'status' => $session->status->value,
            'agent_id' => $session->agent_id,
            'agent_name' => $agentName,
            'experiment_id' => $session->experiment_id,
            'crew_execution_id' => $session->crew_execution_id,
            'parent_session_id' => $session->parent_session_id,
            'forked_at_seq' => $session->forked_at_seq,
            'user_id' => $session->user_id,
            'started_at' => $session->started_at?->toIso8601String(),
            'ended_at' => $session->ended_at?->toIso8601String(),
            'last_heartbeat_at' => $session->last_heartbeat_at?->toIso8601String(),
            'metadata' => $session->metadata,
        ];
    }

    /**
     * @return array{0: list<array<string, mixed>>, 1: bool}
     */
    private function events(AgentSession $session): array
    {
        // Payloads were redacted on write (RedactsSecretsBeforePersist), so the
        // stored values are exported as-is.
        $rows = AgentSessionEvent::withoutGlobalScopes()
            ->where('team_id', $session->team_id)
            ->where('session_id', $session->id)
            ->orderBy('seq')
            ->limit(self::MAX_EVENTS + 1)
            ->get(['seq', 'kind', 'payload', 'created_at']);

        $truncated = $rows->count() > self::MAX_EVENTS;

        $events = $rows->take(self::MAX_EVENTS)
            ->map(fn (AgentSessionEvent $e): array => [
                'seq' => $e->seq,
                'kind' => $e->kind->value,
                'payload' => $e->payload,
                'created_at' => $e->created_at->toIso8601String(),
            ])
            ->values()
            ->all();

        return [$events, $truncated];
    }

    /**
     * @return array{0: list<array<string, mixed>>, 1: bool}
     */
    private function executions(AgentSession $session): array
    {
        $query = AgentExecution::withoutGlobalScopes()->where('team_id', $session->team_id);

        if ($session->experiment_id !== null) {
            $query->where('experiment_id', $session->experiment_id);
        } elseif ($session->agent_id !== null) {
            [$from, $to] = $this->window($session);
            $query->where('agent_id', $session->agent_id)
                ->whereBetween('created_at', [$from, $to]);
        } else {
            return [[], false];
        }

        $rows = $query->orderBy('created_at')
            ->orderBy('id')
            ->limit(self::MAX_EXECUTIONS + 1)
            ->get();

        $truncated = $rows->count() > self::MAX_EXECUTIONS;

        $executions = $rows->take(self::MAX_EXECUTIONS)
            ->map(fn (AgentExecution $e): array => [
                'id' => $e->id,
                'agent_id' => $e->agent_id,
                'status' => $e->status,
                'tools_used' => $e->tools_used,
                'tool_calls_count' => $e->tool_calls_count,
                'llm_steps_count' => $e->llm_steps_count,
                'duration_ms' => $e->duration_ms,
                'cost_credits' => $e->cost_credits,
                'error_message' => $e->error_message,
                'created_at' => $e->created_at?->toIso8601String(),
            ])
            ->values()
            ->all();

        return [$executions, $truncated];
    }

    /**
     * @return array{0: list<array<string, mixed>>, 1: bool}
     */
    private function guardDecisions(AgentSession $session): array
    {
        $agentId = $session->agent_id;
        if ($agentId === null) {
            return [[], false];
        }

        [$from, $to] = $this->window($session);

        $rows = AuditEntry::withoutGlobalScopes()
            ->where('team_id', $session->team_id)
            ->whereIn('event', self::GUARD_EVENTS)
            ->whereBetween('created_at', [$from, $to])
            ->orderBy('created_at')
            ->orderBy('id')
            ->limit(self::MAX_GUARD_DECISIONS + 1)
            ->get(['id', 'event', 'created_at', 'subject_type', 'subject_id', 'properties']);

        $truncated = $rows->count() > self::MAX_GUARD_DECISIONS;

        // Filtering on the agent in PHP avoids a JSON SQL operator, so this
        // behaves the same on SQLite and Postgres.
        $decisions = $rows->take(self::MAX_GUARD_DECISIONS)
            ->filter(function (AuditEntry $entry) use ($agentId): bool {
                // Read through getAttribute(): the casts make properties an
                // array, while the migration-derived type says string.
                $properties = $entry->getAttribute('properties');
                if (is_array($properties) && ($properties['agent_id'] ?? null) === $agentId) {
                    return true;
                }

                return $entry->subject_type === Agent::class && $entry->subject_id === $agentId;
            })
            ->map(function (AuditEntry $entry): array {
                $createdAt = $entry->getAttribute('created_at');

                return [
                    'id' => $entry->id,
                    'event' => $entry->event,
                    'created_at' => $createdAt instanceof CarbonInterface ? $createdAt->toIso8601String() : null,
                    'subject_type' => $entry->subject_type,
                    'subject_id' => $entry->subject_id,
                    'properties' => $entry->getAttribute('properties'),
                ];
            })
            ->values()
            ->all();

        return [$decisions, $truncated];
    }

    /**
     * @return array{0: CarbonInterface, 1: CarbonInterface}
     */
    private function window(AgentSession $session): array
    {
        $from = $session->started_at ?? $session->created_at ?? now();
        $to = $session->ended_at ?? now();

        return [$from, $to];
    }
}

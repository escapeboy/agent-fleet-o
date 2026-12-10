<?php

declare(strict_types=1);

namespace Tests\Feature\Domain\AgentSession;

use App\Domain\Agent\Models\Agent;
use App\Domain\Agent\Models\AgentExecution;
use App\Domain\AgentSession\Actions\AppendSessionEventAction;
use App\Domain\AgentSession\Actions\ExportAgentSessionAction;
use App\Domain\AgentSession\Enums\AgentSessionEventKind;
use App\Domain\AgentSession\Enums\AgentSessionStatus;
use App\Domain\AgentSession\Models\AgentSession;
use App\Domain\Audit\Listeners\LogSafetyViolation;
use App\Domain\Audit\Models\AuditEntry;
use App\Domain\Experiment\Models\Experiment;
use App\Domain\Shared\Models\Team;
use App\Domain\Tool\Services\ToolInputGuard;
use App\Domain\Tool\Services\ToolOutputGuard;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ExportAgentSessionActionTest extends TestCase
{
    use RefreshDatabase;

    private Team $team;

    private Agent $agent;

    protected function setUp(): void
    {
        parent::setUp();

        $user = User::factory()->create();
        $this->team = Team::create([
            'name' => 'Export Test',
            'slug' => 'export-test',
            'owner_id' => $user->id,
            'settings' => [],
        ]);
        $this->agent = Agent::factory()->create(['team_id' => $this->team->id]);
    }

    /**
     * @param  array<model-property<AgentSession>, mixed>  $overrides
     */
    private function makeSession(array $overrides = []): AgentSession
    {
        return AgentSession::withoutGlobalScopes()->create(array_merge([
            'team_id' => $this->team->id,
            'agent_id' => $this->agent->id,
            'status' => AgentSessionStatus::Completed,
            'started_at' => now()->subHour(),
            'ended_at' => now()->addMinute(),
            'last_heartbeat_at' => now(),
            'metadata' => ['source' => 'test'],
        ], $overrides));
    }

    /**
     * @param  array<model-property<AgentExecution>, mixed>  $overrides
     */
    private function makeExecution(array $overrides = [], ?string $createdAt = null): AgentExecution
    {
        $execution = AgentExecution::create(array_merge([
            'agent_id' => $this->agent->id,
            'team_id' => $this->team->id,
            'status' => 'completed',
            'input' => ['task' => 'x'],
            'tools_used' => [['name' => 'search', 'ok' => true]],
            'tool_calls_count' => 1,
            'llm_steps_count' => 2,
            'duration_ms' => 1200,
            'cost_credits' => 7,
        ], $overrides));

        if ($createdAt !== null) {
            AgentExecution::withoutGlobalScopes()->whereKey($execution->id)->update(['created_at' => $createdAt]);
        }

        return $execution;
    }

    /**
     * @param  array<string, mixed>  $properties
     */
    private function makeAudit(string $event, array $properties, string $createdAt, ?string $teamId = null): AuditEntry
    {
        return AuditEntry::create([
            'team_id' => $teamId ?? $this->team->id,
            'event' => $event,
            'properties' => $properties,
            'created_at' => $createdAt,
        ]);
    }

    public function test_export_has_all_blocks_and_ordered_redacted_events(): void
    {
        config(['ai_safety.redact_before_persist' => true]);

        $session = $this->makeSession();
        $append = app(AppendSessionEventAction::class);
        $append->execute($session, AgentSessionEventKind::Wake, ['n' => 1]);
        $append->execute($session, AgentSessionEventKind::ToolCall, ['tool' => 'bash', 'api_key' => 'sk-ant-api03-'.str_repeat('a', 90)]);
        $append->execute($session, AgentSessionEventKind::Note, ['n' => 3]);

        $export = app(ExportAgentSessionAction::class)->execute($session->fresh());

        foreach (['format_version', 'exported_at', 'session', 'events', 'executions', 'guard_decisions', 'limits'] as $key) {
            $this->assertArrayHasKey($key, $export);
        }

        $this->assertSame($session->id, $export['session']['id']);
        $this->assertSame('completed', $export['session']['status']);
        $this->assertSame($this->agent->id, $export['session']['agent_id']);
        $this->assertSame(['source' => 'test'], $export['session']['metadata']);

        $this->assertSame([1, 2, 3], array_column($export['events'], 'seq'));
        $this->assertSame(['wake', 'tool_call', 'note'], array_column($export['events'], 'kind'));

        $stored = $session->events()->where('seq', 2)->firstOrFail();
        $this->assertSame($stored->payload, $export['events'][1]['payload']);
        $this->assertStringNotContainsString(str_repeat('a', 90), (string) json_encode($export));

        $this->assertFalse($export['limits']['events_truncated']);
        $this->assertArrayHasKey('correlation_note', $export['limits']);
    }

    public function test_executions_use_agent_and_session_window(): void
    {
        $session = $this->makeSession();

        $inside = $this->makeExecution();
        $before = $this->makeExecution([], now()->subHours(3)->toDateTimeString());
        $otherAgent = Agent::factory()->create(['team_id' => $this->team->id]);
        $this->makeExecution(['agent_id' => $otherAgent->id]);

        $export = app(ExportAgentSessionAction::class)->execute($session);

        $ids = array_column($export['executions'], 'id');
        $this->assertSame([$inside->id], $ids);
        $this->assertNotContains($before->id, $ids);
        $this->assertSame([['name' => 'search', 'ok' => true]], $export['executions'][0]['tools_used']);
        $this->assertSame(1, $export['executions'][0]['tool_calls_count']);
    }

    public function test_executions_use_experiment_when_set(): void
    {
        $experiment = Experiment::factory()->create(['team_id' => $this->team->id]);
        $session = $this->makeSession(['experiment_id' => $experiment->id]);

        $linked = $this->makeExecution(['experiment_id' => $experiment->id], now()->subHours(5)->toDateTimeString());
        $this->makeExecution();

        $export = app(ExportAgentSessionAction::class)->execute($session);

        $this->assertSame([$linked->id], array_column($export['executions'], 'id'));
    }

    public function test_guard_decisions_match_agent_and_window_only(): void
    {
        $session = $this->makeSession();
        $otherAgent = Agent::factory()->create(['team_id' => $this->team->id]);

        $otherUser = User::factory()->create();
        $otherTeam = Team::create([
            'name' => 'Other',
            'slug' => 'other-export-team',
            'owner_id' => $otherUser->id,
            'settings' => [],
        ]);

        $inWindow = now()->subMinutes(30)->toDateTimeString();
        $match = $this->makeAudit(ToolInputGuard::AUDIT_EVENT, ['agent_id' => $this->agent->id, 'tool' => 'bash'], $inWindow);
        $match2 = $this->makeAudit(LogSafetyViolation::EVENT, ['agent_id' => $this->agent->id, 'rule_id' => 'r1'], now()->subMinutes(10)->toDateTimeString());
        $this->makeAudit(ToolOutputGuard::AUDIT_EVENT, ['agent_id' => $otherAgent->id], $inWindow);
        $this->makeAudit(ToolInputGuard::AUDIT_EVENT, ['agent_id' => $this->agent->id], now()->subHours(3)->toDateTimeString());
        $this->makeAudit('agent.run', ['agent_id' => $this->agent->id], $inWindow);
        $this->makeAudit(ToolInputGuard::AUDIT_EVENT, ['agent_id' => $this->agent->id], $inWindow, $otherTeam->id);

        $export = app(ExportAgentSessionAction::class)->execute($session);

        $this->assertSame([$match->id, $match2->id], array_column($export['guard_decisions'], 'id'));
        $this->assertSame(ToolInputGuard::AUDIT_EVENT, $export['guard_decisions'][0]['event']);
        $this->assertSame('bash', $export['guard_decisions'][0]['properties']['tool']);
    }

    public function test_session_without_agent_has_no_executions_or_guard_decisions(): void
    {
        $session = $this->makeSession(['agent_id' => null]);
        $this->makeExecution();
        $this->makeAudit(ToolInputGuard::AUDIT_EVENT, ['agent_id' => $this->agent->id], now()->subMinutes(5)->toDateTimeString());

        $export = app(ExportAgentSessionAction::class)->execute($session);

        $this->assertSame([], $export['executions']);
        $this->assertSame([], $export['guard_decisions']);
    }
}

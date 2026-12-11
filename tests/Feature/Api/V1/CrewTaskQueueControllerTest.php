<?php

namespace Tests\Feature\Api\V1;

use App\Domain\Agent\Models\Agent;
use App\Domain\AgentChatProtocol\Enums\AdapterKind;
use App\Domain\AgentChatProtocol\Enums\ExternalAgentStatus;
use App\Domain\AgentChatProtocol\Models\ExternalAgent;
use App\Domain\Crew\Enums\CrewExecutionStatus;
use App\Domain\Crew\Enums\CrewTaskStatus;
use App\Domain\Crew\Models\Crew;
use App\Domain\Crew\Models\CrewExecution;
use App\Domain\Crew\Models\CrewTaskExecution;
use App\Domain\Shared\Models\Team;
use App\Models\User;
use Illuminate\Support\Str;

class CrewTaskQueueControllerTest extends ApiTestCase
{
    private function makeAgent(string $teamId): Agent
    {
        return Agent::create([
            'team_id' => $teamId,
            'name' => 'Agent '.uniqid(),
            'slug' => 'agent-'.uniqid(),
            'provider' => 'anthropic',
            'model' => 'claude-sonnet-4-5',
            'status' => 'active',
            'config' => [],
            'capabilities' => [],
            'constraints' => [],
            'budget_spent_credits' => 0,
        ]);
    }

    private function makeCrew(?string $teamId = null, ?string $userId = null): Crew
    {
        $teamId ??= $this->team->id;

        return Crew::create([
            'team_id' => $teamId,
            'user_id' => $userId ?? $this->user->id,
            'coordinator_agent_id' => $this->makeAgent($teamId)->id,
            'qa_agent_id' => $this->makeAgent($teamId)->id,
            'name' => 'Test Crew',
            'slug' => 'test-crew-'.uniqid(),
            'process_type' => 'hierarchical',
            'max_task_iterations' => 3,
            'quality_threshold' => 0.70,
            'status' => 'active',
            'settings' => [],
        ]);
    }

    private function makeRun(Crew $crew, ?string $createdAt = null): CrewExecution
    {
        $run = CrewExecution::create([
            'team_id' => $crew->team_id,
            'crew_id' => $crew->id,
            'goal' => 'g',
            'status' => CrewExecutionStatus::Executing,
        ]);
        if ($createdAt !== null) {
            $run->created_at = now()->parse($createdAt);
            $run->save();
        }

        return $run;
    }

    private function makeTask(CrewExecution $run, CrewTaskStatus $status, int $sortOrder, ?string $externalAgentId = null): CrewTaskExecution
    {
        return CrewTaskExecution::create([
            'crew_execution_id' => $run->id,
            'external_agent_id' => $externalAgentId,
            'title' => 'Task '.$sortOrder.' '.$status->value,
            'description' => 'Do something',
            'status' => $status,
            'input_context' => ['secret' => 'x'],
            'output' => ['result' => 'y'],
            'attempt_number' => 1,
            'max_attempts' => 3,
            'sort_order' => $sortOrder,
        ]);
    }

    private function makeExternalAgent(): ExternalAgent
    {
        return ExternalAgent::create([
            'id' => Str::uuid7()->toString(),
            'team_id' => $this->team->id,
            'name' => 'External Agent',
            'slug' => 'ext-'.substr(Str::uuid7()->toString(), -8),
            'endpoint_url' => 'https://agent.example.com/a2a/v1',
            'adapter_kind' => AdapterKind::A2a->value,
            'protocol_version' => 'a2a',
            'status' => ExternalAgentStatus::Active,
        ]);
    }

    public function test_lists_pending_tasks_across_team_executions(): void
    {
        $this->actingAsApiUser();
        $crew = $this->makeCrew();
        $older = $this->makeRun($crew, '2026-01-01 10:00:00');
        $newer = $this->makeRun($crew, '2026-01-02 10:00:00');

        $n2 = $this->makeTask($newer, CrewTaskStatus::Pending, 1);
        $o2 = $this->makeTask($older, CrewTaskStatus::Blocked, 2);
        $o1 = $this->makeTask($older, CrewTaskStatus::Pending, 1);
        $this->makeTask($older, CrewTaskStatus::Completed, 0);
        $this->makeTask($newer, CrewTaskStatus::Validated, 0);

        $response = $this->getJson('/api/v1/crew-tasks');

        $response->assertOk()->assertJsonCount(3, 'data');
        $this->assertSame([$o1->id, $o2->id, $n2->id], array_column($response->json('data'), 'id'));
        $response->assertJsonPath('data.0.crew_execution_id', $older->id)
            ->assertJsonPath('data.0.crew_id', $crew->id)
            ->assertJsonPath('data.0.status', 'pending')
            ->assertJsonPath('data.1.status', 'blocked');

        $item = $response->json('data.0');
        foreach (['id', 'crew_execution_id', 'crew_id', 'title', 'description', 'status', 'agent_id', 'external_agent_id', 'sort_order', 'depends_on', 'attempt_number', 'claimed_at', 'created_at'] as $key) {
            $this->assertArrayHasKey($key, $item);
        }
        $this->assertArrayNotHasKey('output', $item);
        $this->assertArrayNotHasKey('input_context', $item);
        $this->assertArrayNotHasKey('error_metadata', $item);
    }

    public function test_does_not_leak_other_team_tasks(): void
    {
        $otherOwner = User::factory()->create();
        $otherTeam = Team::create([
            'name' => 'Other Team',
            'slug' => 'other-team',
            'owner_id' => $otherOwner->id,
            'settings' => [],
        ]);
        $otherCrew = $this->makeCrew($otherTeam->id, $otherOwner->id);
        $otherRun = $this->makeRun($otherCrew);
        $foreign = $this->makeTask($otherRun, CrewTaskStatus::Pending, 1);

        $own = $this->makeTask($this->makeRun($this->makeCrew()), CrewTaskStatus::Pending, 1);

        $this->actingAsApiUser();
        $response = $this->getJson('/api/v1/crew-tasks?status=pending,blocked,assigned');

        $response->assertOk();
        $ids = array_column($response->json('data'), 'id');
        $this->assertContains($own->id, $ids);
        $this->assertNotContains($foreign->id, $ids);

        $this->getJson('/api/v1/crew-tasks?crew_id='.$otherCrew->id)
            ->assertOk()
            ->assertJsonCount(0, 'data');
    }

    public function test_filters_by_status_crew_and_external_agent(): void
    {
        $this->actingAsApiUser();
        $crewA = $this->makeCrew();
        $crewB = $this->makeCrew();
        $runA = $this->makeRun($crewA);
        $runB = $this->makeRun($crewB);
        $external = $this->makeExternalAgent();

        $assigned = $this->makeTask($runA, CrewTaskStatus::Assigned, 1);
        $pendingA = $this->makeTask($runA, CrewTaskStatus::Pending, 2);
        $pendingB = $this->makeTask($runB, CrewTaskStatus::Pending, 1, $external->id);

        $this->getJson('/api/v1/crew-tasks?status=assigned')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $assigned->id);

        $byCrew = $this->getJson('/api/v1/crew-tasks?crew_id='.$crewB->id);
        $byCrew->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $pendingB->id);

        $byExternal = $this->getJson('/api/v1/crew-tasks?external_agent_id='.$external->id);
        $byExternal->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $pendingB->id)
            ->assertJsonPath('data.0.external_agent_id', $external->id);

        $this->getJson('/api/v1/crew-tasks?status=pending&crew_id='.$crewA->id)
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $pendingA->id);

        $this->getJson('/api/v1/crew-tasks?status=pending,nonsense')->assertStatus(422);
        $this->getJson('/api/v1/crew-tasks?crew_id=not-a-uuid')->assertStatus(422);
    }

    public function test_requires_authentication(): void
    {
        $this->getJson('/api/v1/crew-tasks')->assertUnauthorized();
    }

    public function test_limit_is_validated_and_applied(): void
    {
        $this->actingAsApiUser();
        $run = $this->makeRun($this->makeCrew());
        $this->makeTask($run, CrewTaskStatus::Pending, 1);
        $this->makeTask($run, CrewTaskStatus::Pending, 2);

        $this->getJson('/api/v1/crew-tasks?limit=1')->assertOk()->assertJsonCount(1, 'data');
        $this->getJson('/api/v1/crew-tasks?limit=0')->assertStatus(422);
        $this->getJson('/api/v1/crew-tasks?limit=201')->assertStatus(422);
    }
}

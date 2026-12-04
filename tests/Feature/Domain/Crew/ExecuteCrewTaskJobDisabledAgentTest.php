<?php

namespace Tests\Feature\Domain\Crew;

use App\Domain\Agent\Actions\ExecuteAgentAction;
use App\Domain\Agent\Enums\AgentStatus;
use App\Domain\Agent\Models\Agent;
use App\Domain\Agent\Models\AgentExecution;
use App\Domain\Crew\Enums\CrewExecutionStatus;
use App\Domain\Crew\Enums\CrewMemberRole;
use App\Domain\Crew\Enums\CrewProcessType;
use App\Domain\Crew\Enums\CrewTaskStatus;
use App\Domain\Crew\Jobs\ExecuteCrewTaskJob;
use App\Domain\Crew\Models\Crew;
use App\Domain\Crew\Models\CrewExecution;
use App\Domain\Crew\Models\CrewMember;
use App\Domain\Crew\Models\CrewTaskExecution;
use App\Domain\Shared\Models\Team;
use App\Infrastructure\AI\Contracts\AiGatewayInterface;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Mockery;
use Tests\TestCase;

class ExecuteCrewTaskJobDisabledAgentTest extends TestCase
{
    use RefreshDatabase;

    private Team $team;

    private Agent $agent;

    private Crew $crew;

    protected function setUp(): void
    {
        parent::setUp();

        $user = User::factory()->create();
        $this->team = Team::create([
            'name' => 'Disabled Crew Agent Team',
            'slug' => 'disabled-crew-agent-'.uniqid(),
            'owner_id' => $user->id,
            'settings' => [],
        ]);

        $this->agent = Agent::factory()->create([
            'team_id' => $this->team->id,
            'status' => AgentStatus::Disabled,
        ]);
        $this->crew = Crew::factory()->create([
            'team_id' => $this->team->id,
            'coordinator_agent_id' => $this->agent->id,
            'qa_agent_id' => $this->agent->id,
        ]);

        CrewMember::create([
            'crew_id' => $this->crew->id,
            'agent_id' => $this->agent->id,
            'role' => CrewMemberRole::Worker,
            'sort_order' => 0,
            'config' => [],
        ]);
    }

    public function test_task_for_disabled_agent_fails_with_clear_error(): void
    {
        Bus::fake();

        $gateway = Mockery::mock(AiGatewayInterface::class);
        $gateway->shouldNotReceive('complete');
        $gateway->shouldNotReceive('stream');
        $gateway->shouldReceive('estimateCost')->andReturn(0)->byDefault();
        $this->app->instance(AiGatewayInterface::class, $gateway);

        $execution = CrewExecution::create([
            'team_id' => $this->team->id,
            'crew_id' => $this->crew->id,
            'status' => CrewExecutionStatus::Executing,
            'goal' => 'Test disabled agent',
            'config_snapshot' => ['process_type' => CrewProcessType::Sequential->value],
            'started_at' => now(),
        ]);

        $task = CrewTaskExecution::create([
            'crew_execution_id' => $execution->id,
            'agent_id' => $this->agent->id,
            'title' => 'Task 1',
            'description' => 'Task 1 description',
            'status' => CrewTaskStatus::Assigned,
            'depends_on' => [],
            'sort_order' => 1,
        ]);

        $job = new ExecuteCrewTaskJob(
            crewExecutionId: $execution->id,
            taskExecutionId: $task->id,
            teamId: $this->team->id,
        );
        $job->handle(app(ExecuteAgentAction::class));

        // failTask hands the task to the orchestrator, which may reset its
        // status for a retry; error_message survives that reset.
        $fresh = $task->fresh();
        $this->assertNotNull($fresh);
        $this->assertNotSame(CrewTaskStatus::Completed, $fresh->status);
        $this->assertStringContainsString('Agent is disabled', (string) $fresh->error_message);

        $agentExecution = AgentExecution::withoutGlobalScopes()
            ->where('agent_id', $this->agent->id)
            ->latest()
            ->first();
        $this->assertNotNull($agentExecution);
        $this->assertSame('failed', $agentExecution->status);
        $this->assertSame(ExecuteAgentAction::DISABLED_ERROR, $agentExecution->error_message);
    }
}

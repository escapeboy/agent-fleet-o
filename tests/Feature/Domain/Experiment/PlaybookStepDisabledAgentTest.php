<?php

namespace Tests\Feature\Domain\Experiment;

use App\Domain\Agent\Actions\ExecuteAgentAction;
use App\Domain\Agent\Models\Agent;
use App\Domain\Budget\Enums\LedgerType;
use App\Domain\Budget\Models\CreditLedger;
use App\Domain\Experiment\Enums\ExperimentStatus;
use App\Domain\Experiment\Enums\ExperimentTrack;
use App\Domain\Experiment\Models\Experiment;
use App\Domain\Experiment\Models\PlaybookStep;
use App\Domain\Experiment\Pipeline\ExecutePlaybookStepJob;
use App\Domain\Experiment\Services\CheckpointManager;
use App\Domain\Experiment\Services\StepOutputBroadcaster;
use App\Domain\Experiment\Services\WorkflowSnapshotRecorder;
use App\Domain\Shared\Models\Team;
use App\Domain\Skill\Actions\ExecuteSkillAction;
use App\Domain\Skill\Models\Skill;
use App\Infrastructure\AI\Contracts\AiGatewayInterface;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PlaybookStepDisabledAgentTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private Team $team;

    private Experiment $experiment;

    private PlaybookStep $step;

    protected function setUp(): void
    {
        parent::setUp();

        $this->user = User::factory()->create();
        $this->team = Team::create([
            'name' => 'Test Team',
            'slug' => 'test-team-disabled',
            'owner_id' => $this->user->id,
            'settings' => [],
        ]);
        $this->user->update(['current_team_id' => $this->team->id]);
        $this->team->users()->attach($this->user, ['role' => 'owner']);
        $this->actingAs($this->user);

        CreditLedger::withoutGlobalScopes()->create([
            'team_id' => $this->team->id,
            'user_id' => $this->user->id,
            'type' => LedgerType::Purchase,
            'amount' => 100000,
            'balance_after' => 100000,
            'description' => 'Test balance',
        ]);

        $agent = Agent::withoutGlobalScopes()->create([
            'team_id' => $this->team->id,
            'name' => 'Disabled Agent',
            'slug' => 'disabled-agent',
            'role' => 'assistant',
            'goal' => 'Test',
            'backstory' => 'Test',
            'status' => 'disabled',
            'provider' => 'openai',
            'model' => 'gpt-4o-mini',
        ]);

        // A skill keeps the "no skills or tools" config error out of the way.
        $skill = Skill::create([
            'team_id' => $this->team->id,
            'name' => 'Test Skill',
            'slug' => 'test-skill-'.uniqid(),
            'type' => 'llm',
            'status' => 'active',
            'configuration' => [],
        ]);
        $agent->skills()->attach($skill->id, ['priority' => 1]);

        $this->experiment = Experiment::withoutGlobalScopes()->create([
            'team_id' => $this->team->id,
            'user_id' => $this->user->id,
            'title' => 'Test Experiment',
            'thesis' => 'Test thesis',
            'track' => ExperimentTrack::Workflow,
            'status' => ExperimentStatus::Executing,
            'constraints' => [],
        ]);

        $this->step = PlaybookStep::withoutGlobalScopes()->create([
            'experiment_id' => $this->experiment->id,
            'agent_id' => $agent->id,
            'order' => 1,
            'status' => 'pending',
            'input_mapping' => [],
        ]);

        $checkpointManager = $this->mock(CheckpointManager::class);
        $checkpointManager->shouldReceive('generateIdempotencyKey')->andReturn('test-key');
        $checkpointManager->shouldReceive('getIdempotentResult')->andReturnNull();
        $checkpointManager->shouldReceive('writeCheckpoint')->andReturnNull();
        $checkpointManager->shouldReceive('startHeartbeat')->andReturn(fn () => null);
        $checkpointManager->shouldReceive('flushPendingCheckpoints')->andReturnNull();
        $checkpointManager->shouldReceive('clearCheckpoint')->andReturnNull();

        $broadcaster = $this->mock(StepOutputBroadcaster::class);
        $broadcaster->shouldReceive('broadcastNodeStatus')->andReturnNull();

        $snapshotRecorder = $this->mock(WorkflowSnapshotRecorder::class);
        $snapshotRecorder->shouldReceive('record')->andReturnNull();
    }

    public function test_step_with_disabled_agent_fails_on_first_attempt_without_retry(): void
    {
        $gateway = $this->mock(AiGatewayInterface::class);
        $gateway->shouldNotReceive('complete');

        $job = new ExecutePlaybookStepJob(
            stepId: $this->step->id,
            experimentId: $this->experiment->id,
            teamId: $this->team->id,
        );

        try {
            $job->handle(
                app(ExecuteAgentAction::class),
                app(ExecuteSkillAction::class),
            );
        } catch (\RuntimeException) {
            // The job may re-throw; what matters is the step state below.
        }

        $this->step->refresh();
        $this->assertSame('failed', $this->step->status, 'A disabled agent must fail the step at once, not reset it for a retry');
        $this->assertStringContainsString('Agent is disabled', (string) $this->step->error_message);
    }
}

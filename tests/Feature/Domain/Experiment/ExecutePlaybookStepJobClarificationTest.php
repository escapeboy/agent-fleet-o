<?php

namespace Tests\Feature\Domain\Experiment;

use App\Domain\Agent\Actions\ExecuteAgentAction;
use App\Domain\Agent\Models\Agent;
use App\Domain\Approval\Enums\ApprovalStatus;
use App\Domain\Approval\Models\ApprovalRequest;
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
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Mockery\MockInterface;
use Tests\TestCase;

class ExecutePlaybookStepJobClarificationTest extends TestCase
{
    use RefreshDatabase;

    private Team $team;

    private Experiment $experiment;

    private PlaybookStep $step;

    protected function setUp(): void
    {
        parent::setUp();

        $user = User::factory()->create();
        $this->team = Team::factory()->create(['owner_id' => $user->id]);
        $agent = Agent::factory()->create(['team_id' => $this->team->id]);
        $this->experiment = Experiment::factory()->create([
            'team_id' => $this->team->id,
            'user_id' => $user->id,
            'status' => ExperimentStatus::Executing,
            'track' => ExperimentTrack::Growth,
            'constraints' => [],
        ]);
        $this->step = PlaybookStep::create([
            'experiment_id' => $this->experiment->id,
            'agent_id' => $agent->id,
            'order' => 1,
            'status' => 'pending',
            'input_mapping' => [],
        ]);

        $checkpointManager = $this->mock(CheckpointManager::class);
        $checkpointManager->shouldReceive('generateIdempotencyKey')->andReturn('test-key');
        $checkpointManager->shouldReceive('getIdempotentResult')->andReturnNull();
        $checkpointManager->shouldReceive('writeCheckpoint', 'flushPendingCheckpoints', 'clearCheckpoint', 'storeIdempotentResult')->andReturnNull();
        $checkpointManager->shouldReceive('startHeartbeat')->andReturn(fn () => null);

        $this->mock(StepOutputBroadcaster::class)->shouldReceive('broadcastNodeStatus')->andReturnNull();
        $this->mock(WorkflowSnapshotRecorder::class)->shouldReceive('record')->andReturnNull();
    }

    public function test_job_without_overrides_passes_the_latest_approved_answer(): void
    {
        $this->clarification('Old answer', reviewedAt: now()->subHour());
        $this->clarification('New answer');

        $input = $this->runStep();

        $this->assertSame('New answer', $input['clarification_answer'] ?? null);
    }

    public function test_other_clarifications_are_ignored(): void
    {
        $this->clarification('pending', status: ApprovalStatus::Pending);
        $this->clarification('rejected', status: ApprovalStatus::Rejected);
        $this->clarification('other step', stepId: '00000000-0000-0000-0000-000000000000');
        $other = Experiment::factory()->create(['team_id' => $this->team->id]);
        $this->clarification('other experiment', experimentId: $other->id);

        $input = $this->runStep();

        $this->assertArrayNotHasKey('clarification_answer', $input);
    }

    public function test_an_override_answer_wins(): void
    {
        $this->clarification('Stored answer');

        $input = $this->runStep(['clarification_answer' => 'Override']);

        $this->assertSame('Override', $input['clarification_answer']);
    }

    private function clarification(
        string $answer,
        ApprovalStatus $status = ApprovalStatus::Approved,
        ?string $stepId = null,
        ?string $experimentId = null,
        ?\DateTimeInterface $reviewedAt = null,
    ): void {
        ApprovalRequest::create([
            'team_id' => $this->team->id,
            'experiment_id' => $experimentId ?? $this->experiment->id,
            'status' => $status,
            'context' => ['type' => 'clarification', 'step_id' => $stepId ?? $this->step->id],
            'form_schema' => ['fields' => [['name' => 'answer', 'label' => 'Q', 'type' => 'textarea']]],
            'form_response' => ['answer' => $answer],
            'reviewed_at' => $reviewedAt ?? now(),
        ]);
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function runStep(array $overrides = []): array
    {
        $seen = [];
        $this->mock(ExecuteAgentAction::class, function (MockInterface $mock) use (&$seen) {
            $mock->shouldReceive('execute')->once()->andReturnUsing(function (...$args) use (&$seen) {
                $seen = $args['input'] ?? $args[1];

                return ['output' => ['result' => 'ok'], 'execution' => (object) ['cost_credits' => 0, 'duration_ms' => 1, 'error_message' => null]];
            });
        });

        (new ExecutePlaybookStepJob($this->step->id, $this->experiment->id, $this->team->id, $overrides))
            ->handle(app(ExecuteAgentAction::class), app(ExecuteSkillAction::class));

        return $seen;
    }
}

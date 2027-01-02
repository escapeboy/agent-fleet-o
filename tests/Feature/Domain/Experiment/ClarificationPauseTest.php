<?php

namespace Tests\Feature\Domain\Experiment;

use App\Domain\Approval\Enums\ApprovalStatus;
use App\Domain\Approval\Models\ApprovalRequest;
use App\Domain\Experiment\Actions\TransitionExperimentAction;
use App\Domain\Experiment\Enums\ExperimentStatus;
use App\Domain\Experiment\Enums\ExperimentTrack;
use App\Domain\Experiment\Models\Experiment;
use App\Domain\Experiment\Models\PlaybookStep;
use App\Domain\Experiment\Pipeline\CreateOutboundProposals;
use App\Domain\Experiment\Pipeline\PlaybookExecutor;
use App\Domain\Shared\Models\Team;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Queue;
use ReflectionMethod;
use Tests\TestCase;

class ClarificationPauseTest extends TestCase
{
    use RefreshDatabase;

    private Team $team;

    protected function setUp(): void
    {
        parent::setUp();

        $owner = User::factory()->create();
        $this->team = Team::factory()->create(['owner_id' => $owner->id]);
    }

    public function test_pause_for_a_question_queues_no_outbound_proposals(): void
    {
        Queue::fake();
        $experiment = $this->makeExperiment(ExperimentStatus::Executing);
        ApprovalRequest::create([
            'team_id' => $this->team->id,
            'experiment_id' => $experiment->id,
            'status' => ApprovalStatus::Pending,
            'context' => ['type' => 'clarification'],
        ]);

        $this->pause($experiment);

        $this->assertSame(ExperimentStatus::AwaitingApproval, $experiment->fresh()?->status);
        Queue::assertNotPushed(CreateOutboundProposals::class);
    }

    public function test_the_same_move_without_a_question_still_queues_them(): void
    {
        Queue::fake();
        $experiment = $this->makeExperiment(ExperimentStatus::Executing);

        $this->pause($experiment);

        Queue::assertPushed(CreateOutboundProposals::class);
    }

    public function test_playbook_does_not_start_the_next_group_while_awaiting_an_answer(): void
    {
        Bus::fake();
        $experiment = $this->makeExperiment(ExperimentStatus::AwaitingApproval);

        $this->completeFirstGroup($experiment);

        Bus::assertNothingBatched();
    }

    public function test_playbook_starts_the_next_group_while_executing(): void
    {
        Bus::fake();
        $experiment = $this->makeExperiment(ExperimentStatus::Executing);

        $this->completeFirstGroup($experiment);

        Bus::assertBatchCount(1);
    }

    private function makeExperiment(ExperimentStatus $status): Experiment
    {
        return Experiment::factory()->create([
            'team_id' => $this->team->id,
            'status' => $status,
            'track' => ExperimentTrack::Growth,
        ]);
    }

    private function pause(Experiment $experiment): void
    {
        app(TransitionExperimentAction::class)->execute(
            experiment: $experiment,
            toState: ExperimentStatus::AwaitingApproval,
            reason: 'question',
        );
    }

    private function completeFirstGroup(Experiment $experiment): void
    {
        $groups = [];
        foreach ([1, 2] as $order) {
            $groups[] = [PlaybookStep::create([
                'experiment_id' => $experiment->id,
                'order' => $order,
                'status' => 'pending',
            ])->id];
        }

        (new ReflectionMethod(PlaybookExecutor::class, 'onGroupCompleted'))
            ->invoke(null, $experiment->id, $groups, 0);
    }
}

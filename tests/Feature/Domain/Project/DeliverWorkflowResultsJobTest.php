<?php

namespace Tests\Feature\Domain\Project;

use App\Domain\Agent\Models\Agent;
use App\Domain\Crew\Enums\CrewExecutionStatus;
use App\Domain\Crew\Enums\CrewProcessType;
use App\Domain\Crew\Models\Crew;
use App\Domain\Crew\Models\CrewExecution;
use App\Domain\Outbound\Actions\SendOutboundAction;
use App\Domain\Outbound\Connectors\SlackConnector;
use App\Domain\Outbound\Enums\OutboundActionStatus;
use App\Domain\Outbound\Models\OutboundAction;
use App\Domain\Outbound\Models\OutboundProposal;
use App\Domain\Project\Enums\ProjectRunDeliveryFailure;
use App\Domain\Project\Enums\ProjectRunDeliveryStatus;
use App\Domain\Project\Enums\ProjectRunStatus;
use App\Domain\Project\Jobs\DeliverWorkflowResultsJob;
use App\Domain\Project\Models\Project;
use App\Domain\Project\Models\ProjectRun;
use App\Domain\Shared\Models\Team;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Mockery\MockInterface;
use Tests\TestCase;

class DeliverWorkflowResultsJobTest extends TestCase
{
    use RefreshDatabase;

    private const SLACK = ['channel' => 'slack', 'webhook_url' => 'https://example.com/hook'];

    public function test_sent_action_marks_the_run_delivered(): void
    {
        $run = $this->makeRun(self::SLACK);
        $this->mockSend()->shouldReceive('execute')->once()
            ->andReturn(new OutboundAction(['status' => OutboundActionStatus::Sent]));

        $this->deliver($run);

        $run = $run->fresh();
        $this->assertSame(ProjectRunDeliveryStatus::Delivered, $run->getAttribute('delivery_status'));
        $this->assertNotNull($run->getAttribute('delivery_attempted_at'));
        $this->assertNull($run->getAttribute('delivery_error'));
    }

    public function test_failed_action_returned_without_an_exception_marks_the_run_failed(): void
    {
        $run = $this->makeRun(self::SLACK);
        Http::fake(['*' => Http::response('no_service', 404)]);
        $this->mockSend()->shouldReceive('execute')->once()
            ->andReturnUsing(fn (OutboundProposal $proposal) => (new SlackConnector)->send($proposal));

        $this->deliver($run);

        $this->assertFailedWith($run, ProjectRunDeliveryFailure::TargetNotFound);
    }

    public function test_skipped_action_marks_the_run_not_configured(): void
    {
        $run = $this->makeRun(self::SLACK);
        $this->mockSend()->shouldReceive('execute')->once()
            ->andReturn(new OutboundAction(['status' => OutboundActionStatus::Skipped]));

        $this->deliver($run);

        $this->assertFailedWith($run, ProjectRunDeliveryFailure::NotConfigured);
    }

    public function test_thrown_exception_marks_the_run_failed_without_storing_its_text(): void
    {
        $run = $this->makeRun(self::SLACK);
        $this->mockSend()->shouldReceive('execute')->once()->andThrow(new \RuntimeException(
            'POST https://hooks.example.com/services/abc token=NotARealToken123 for person@example.com',
        ));

        $this->deliver($run);

        $this->assertFailedWith($run, ProjectRunDeliveryFailure::Unexpected);
        $stored = (string) json_encode($run->fresh()->getAttributes(), JSON_UNESCAPED_SLASHES);
        $this->assertStringNotContainsString('hooks.example.com', $stored);
        $this->assertStringNotContainsString('NotARealToken123', $stored);
        $this->assertStringNotContainsString('person@example.com', $stored);
    }

    public function test_run_without_a_delivery_channel_records_nothing_and_sends_nothing(): void
    {
        $this->mockSend()->shouldNotReceive('execute');

        foreach ([['channel' => 'none'], []] as $config) {
            $run = $this->makeRun($config);

            $this->deliver($run);

            $run = $run->fresh();
            $this->assertArrayHasKey('delivery_status', $run->getAttributes());
            $this->assertNull($run->getAttribute('delivery_status'));
            $this->assertNull($run->getAttribute('delivery_error'));
            $this->assertNull($run->getAttribute('delivery_attempted_at'));
        }
    }

    public function test_later_success_replaces_an_earlier_failure(): void
    {
        $run = $this->makeRun(self::SLACK);
        $this->mockSend()->shouldReceive('execute')->twice()->andReturn(
            new OutboundAction(['status' => OutboundActionStatus::Skipped]),
            new OutboundAction(['status' => OutboundActionStatus::Sent]),
        );

        $this->deliver($run);
        $this->deliver($run);

        $run = $run->fresh();
        $this->assertSame(ProjectRunDeliveryStatus::Delivered, $run->getAttribute('delivery_status'));
        $this->assertNull($run->getAttribute('delivery_error'));
    }

    public function test_failed_hook_records_a_failure_but_keeps_a_delivered_marker(): void
    {
        $run = $this->makeRun(self::SLACK);
        $job = new DeliverWorkflowResultsJob($run->id);

        $job->failed(new \RuntimeException('Timed out'));

        $this->assertFailedWith($run, ProjectRunDeliveryFailure::Unexpected);

        $run->fresh()->update(['delivery_status' => ProjectRunDeliveryStatus::Delivered, 'delivery_error' => null]);
        $job->failed(new \RuntimeException('Timed out'));

        $this->assertSame(ProjectRunDeliveryStatus::Delivered, $run->fresh()->getAttribute('delivery_status'));
        $this->assertNull($run->fresh()->getAttribute('delivery_error'));
    }

    private function mockSend(): MockInterface
    {
        return $this->mock(SendOutboundAction::class);
    }

    private function deliver(ProjectRun $run): void
    {
        app()->call([new DeliverWorkflowResultsJob($run->id), 'handle']);
    }

    private function assertFailedWith(ProjectRun $run, ProjectRunDeliveryFailure $reason): void
    {
        $run = $run->fresh();
        $this->assertSame(ProjectRunDeliveryStatus::Failed, $run->getAttribute('delivery_status'));
        $this->assertSame($reason, $run->getAttribute('delivery_error'));
        $this->assertNotNull($run->getAttribute('delivery_attempted_at'));
    }

    /** @param  array<string, mixed>  $deliveryConfig */
    private function makeRun(array $deliveryConfig): ProjectRun
    {
        $user = User::factory()->create();
        $team = Team::factory()->create(['owner_id' => $user->id]);
        $agent = Agent::factory()->create(['team_id' => $team->id]);
        $crew = Crew::factory()->create([
            'team_id' => $team->id,
            'user_id' => $user->id,
            'coordinator_agent_id' => $agent->id,
            'qa_agent_id' => $agent->id,
        ]);
        $project = Project::factory()->active()->create([
            'team_id' => $team->id,
            'user_id' => $user->id,
            'crew_id' => $crew->id,
            'delivery_config' => $deliveryConfig,
        ]);
        $execution = CrewExecution::create([
            'team_id' => $team->id,
            'crew_id' => $crew->id,
            'goal' => 'Delivery test',
            'status' => CrewExecutionStatus::Executing,
            'config_snapshot' => ['process_type' => CrewProcessType::Sequential->value],
            'total_cost_credits' => 0,
            'started_at' => now(),
        ]);

        return ProjectRun::factory()->create([
            'project_id' => $project->id,
            'run_number' => 1,
            'status' => ProjectRunStatus::Running,
            'crew_execution_id' => $execution->id,
            'started_at' => now(),
        ]);
    }
}

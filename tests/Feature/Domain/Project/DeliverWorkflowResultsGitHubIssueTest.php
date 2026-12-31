<?php

namespace Tests\Feature\Domain\Project;

use App\Domain\Agent\Models\Agent;
use App\Domain\Crew\Enums\CrewExecutionStatus;
use App\Domain\Crew\Models\Crew;
use App\Domain\Crew\Models\CrewExecution;
use App\Domain\Outbound\Actions\SendOutboundAction;
use App\Domain\Outbound\Enums\OutboundActionStatus;
use App\Domain\Outbound\Enums\OutboundChannel;
use App\Domain\Outbound\Enums\OutboundProposalStatus;
use App\Domain\Outbound\Models\OutboundAction;
use App\Domain\Outbound\Models\OutboundProposal;
use App\Domain\Project\Enums\ProjectRunDeliveryStatus;
use App\Domain\Project\Enums\ProjectRunStatus;
use App\Domain\Project\Jobs\DeliverWorkflowResultsJob;
use App\Domain\Project\Models\Project;
use App\Domain\Project\Models\ProjectRun;
use App\Domain\Signal\Models\Signal;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class DeliverWorkflowResultsGitHubIssueTest extends TestCase
{
    use RefreshDatabase;

    public function test_issue_run_creates_an_approved_comment_proposal(): void
    {
        $run = $this->makeRun('Fixed the bug.');
        $this->expectSend();

        $this->deliver($run);

        $proposal = OutboundProposal::withoutGlobalScopes()->sole();
        $this->assertSame(OutboundChannel::from('github_issue'), $proposal->channel);
        $this->assertSame(OutboundProposalStatus::Approved, $proposal->status);
        $this->assertEquals(
            ['owner' => 'acme', 'repo' => 'widgets', 'issue_number' => 7, 'project_run_id' => $run->id],
            $proposal->target,
        );
        $body = $proposal->content['body'];
        $this->assertStringStartsWith('Fixed the bug.', $body);
        $this->assertStringContainsString('automated reply', $body);
        $this->assertStringNotContainsString('Secret project title', $body);
        $this->assertSame(ProjectRunDeliveryStatus::Delivered, $run->fresh()->getAttribute('delivery_status'));
    }

    public function test_run_without_an_issue_signal_creates_nothing(): void
    {
        $run = $this->makeRun('Done.', withSignal: false);
        $this->mock(SendOutboundAction::class)->shouldNotReceive('execute');

        $this->deliver($run);

        $this->assertSame(0, OutboundProposal::withoutGlobalScopes()->count());
        $this->assertNull($run->fresh()->getAttribute('delivery_status'));
    }

    public function test_repository_and_issue_are_never_taken_from_the_delivery_config(): void
    {
        $run = $this->makeRun('Done.', config: ['target' => 'other/repo', 'owner' => 'other', 'issue_number' => 99]);
        $this->expectSend();

        $this->deliver($run);

        $target = OutboundProposal::withoutGlobalScopes()->sole()->target;
        $this->assertSame(['acme', 'widgets', 7], [$target['owner'], $target['repo'], $target['issue_number']]);
    }

    public function test_mentions_are_broken_but_email_addresses_are_kept(): void
    {
        $run = $this->makeRun('@alice and (@acme/team), mail bob@example.com');
        $this->expectSend();

        $this->deliver($run);

        $body = OutboundProposal::withoutGlobalScopes()->sole()->content['body'];
        $this->assertStringContainsString("@\u{200B}alice and (@\u{200B}acme/team), mail bob@example.com", $body);
    }

    public function test_mentions_written_as_html_entities_are_broken(): void
    {
        $run = $this->makeRun('&#64;alice &#x40;bob &commat;carol dave&#64;example.com');
        $this->expectSend();

        $this->deliver($run);

        $body = OutboundProposal::withoutGlobalScopes()->sole()->content['body'];
        $this->assertStringContainsString("@\u{200B}alice @\u{200B}bob @\u{200B}carol dave@example.com", $body);
    }

    public function test_comment_waiting_for_approval_does_not_mark_the_run_failed(): void
    {
        $run = $this->makeRun('Done.');
        $this->expectSend(OutboundActionStatus::Queued);

        $this->deliver($run);

        $this->assertNull($run->fresh()->getAttribute('delivery_status'));
        $this->assertNull($run->fresh()->getAttribute('delivery_error'));
    }

    public function test_body_length_depends_on_the_format(): void
    {
        foreach (['summary' => 2000, 'full' => 60000, 'json' => 60000] as $format => $limit) {
            $run = $this->makeRun(str_repeat('@a ', 30000), config: ['format' => $format]);
            $this->expectSend();

            $this->deliver($run);

            $body = OutboundProposal::withoutGlobalScopes()->latest('id')->get()
                ->firstOrFail(fn (OutboundProposal $p) => $p->target['project_run_id'] === $run->id)
                ->content['body'];
            $this->assertGreaterThanOrEqual($limit, mb_strlen($body), $format);
            $this->assertLessThan($limit + 200, mb_strlen($body), $format);
        }
    }

    public function test_failed_comment_marks_the_run_failed(): void
    {
        $run = $this->makeRun('Done.');
        $this->expectSend(OutboundActionStatus::Failed);

        $this->deliver($run);

        $this->assertSame(ProjectRunDeliveryStatus::Failed, $run->fresh()->getAttribute('delivery_status'));
    }

    private function expectSend(OutboundActionStatus $status = OutboundActionStatus::Sent): void
    {
        $this->mock(SendOutboundAction::class)->shouldReceive('execute')->once()
            ->andReturn(new OutboundAction(['status' => $status]));
    }

    private function deliver(ProjectRun $run): void
    {
        app()->call([new DeliverWorkflowResultsJob($run->id), 'handle']);
    }

    /** @param  array<string, mixed>  $config */
    private function makeRun(string $output, bool $withSignal = true, array $config = []): ProjectRun
    {
        $project = Project::factory()->active()->create([
            'title' => 'Secret project title',
            'delivery_config' => ['channel' => 'github_issue'] + $config,
        ]);
        $agent = Agent::factory()->create(['team_id' => $project->team_id]);
        $crew = Crew::factory()->create([
            'team_id' => $project->team_id,
            'user_id' => $project->user_id,
            'coordinator_agent_id' => $agent->id,
            'qa_agent_id' => $agent->id,
        ]);
        $execution = CrewExecution::create([
            'team_id' => $project->team_id,
            'crew_id' => $crew->id,
            'goal' => 'Delivery test',
            'status' => CrewExecutionStatus::Completed,
            'config_snapshot' => [],
            'total_cost_credits' => 0,
            'started_at' => now(),
        ]);
        $signal = $withSignal ? Signal::factory()->create([
            'team_id' => $project->team_id,
            'experiment_id' => null,
            'source_type' => 'github_issues',
            'payload' => ['repo' => 'acme/widgets', 'issue_number' => 7],
        ]) : null;

        return ProjectRun::factory()->create([
            'project_id' => $project->id,
            'signal_id' => $signal?->id,
            'crew_execution_id' => $execution->id,
            'status' => ProjectRunStatus::Completed,
            'output_summary' => $output,
        ]);
    }
}

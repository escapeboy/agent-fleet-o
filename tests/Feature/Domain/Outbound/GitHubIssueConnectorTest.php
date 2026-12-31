<?php

namespace Tests\Feature\Domain\Outbound;

use App\Domain\Credential\Models\Credential;
use App\Domain\Integration\Enums\IntegrationStatus;
use App\Domain\Integration\Models\Integration;
use App\Domain\Outbound\Connectors\GitHubIssueConnector;
use App\Domain\Outbound\Enums\OutboundActionStatus;
use App\Domain\Outbound\Enums\OutboundChannel;
use App\Domain\Outbound\Models\OutboundAction;
use App\Domain\Outbound\Models\OutboundProposal;
use App\Domain\Shared\Models\Team;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class GitHubIssueConnectorTest extends TestCase
{
    use RefreshDatabase;

    private Team $team;

    protected function setUp(): void
    {
        parent::setUp();
        $this->team = Team::factory()->create();
    }

    public function test_posts_a_comment_with_the_token_of_the_oldest_integration(): void
    {
        Http::fake(['api.github.com/*' => Http::response(['id' => 555], 201)]);
        $this->integration('first-token', ageInDays: 2);
        $this->integration('second-token');

        $action = $this->send($this->proposal());

        $this->assertSame(OutboundActionStatus::Sent, $action->status);
        $this->assertSame('555', $action->external_id);
        Http::assertSentCount(1);
        Http::assertSent(fn ($request) => $request->url() === 'https://api.github.com/repos/acme/widgets/issues/7/comments'
            && $request->hasHeader('Authorization', 'Bearer first-token')
            && $request['body'] === 'Hello');
    }

    /** @return array<string, array{0: int, 1: string}> */
    public static function errorReplies(): array
    {
        return ['not found' => [404, 'Not Found'], 'locked' => [403, 'Issue is locked']];
    }

    #[DataProvider('errorReplies')]
    public function test_error_reply_without_an_id_is_failed_and_keeps_the_integration_active(int $status, string $message): void
    {
        Http::fake(['api.github.com/*' => Http::response(['message' => $message, 'status' => (string) $status], $status)]);
        $integration = $this->integration('token');

        $action = $this->send($this->proposal());

        $this->assertSame(OutboundActionStatus::Failed, $action->status);
        $this->assertSame($message, $this->response($action)['error']);
        $this->assertSame($status, $this->response($action)['status']);
        $this->assertSame(IntegrationStatus::Active, $integration->refresh()->status);
    }

    public function test_fails_without_an_active_github_integration_of_the_team(): void
    {
        Http::fake();
        $this->integration('deleted')->delete();
        $this->integration('off', ['status' => IntegrationStatus::Disconnected]);
        $this->integration('slack', ['driver' => 'slack']);
        $this->integration('foreign', ['team_id' => Team::factory()->create()->id]);

        $action = $this->send($this->proposal());

        $this->assertSame(OutboundActionStatus::Failed, $action->status);
        $this->assertStringContainsString('connect GitHub', (string) $this->response($action)['error']);
        Http::assertNothingSent();
    }

    public function test_does_not_comment_twice_for_the_same_run_and_issue(): void
    {
        Http::fake(['api.github.com/*' => Http::response(['id' => 1], 201)]);
        $this->integration('token');

        $first = $this->send($this->proposal());
        $second = $this->send($this->proposal());

        $this->assertSame($first->id, $second->id);
        Http::assertSentCount(1);
    }

    public function test_posts_the_new_result_of_a_run_that_completed_again(): void
    {
        Http::fake(['api.github.com/*' => Http::response(['id' => 1], 201)]);
        $this->integration('token');

        $this->send($this->proposal());
        $rerun = $this->proposal();
        $rerun->update(['content' => ['body' => 'Corrected']]);
        $action = $this->send($rerun);

        $this->assertSame($rerun->id, $action->outbound_proposal_id);
        Http::assertSentCount(2);
        Http::assertSent(fn ($request) => $request['body'] === 'Corrected');
    }

    public function test_incomplete_target_is_failed_without_a_request(): void
    {
        Http::fake();
        $this->integration('token');

        $action = $this->send($this->proposal(['owner' => 'acme', 'repo' => 'widgets']));

        $this->assertSame(OutboundActionStatus::Failed, $action->status);
        Http::assertNothingSent();
    }

    public function test_team_policy_ask_queues_the_comment_for_approval(): void
    {
        Http::fake();
        $this->integration('token');
        $this->policyForMediumRisk('ask');

        $action = $this->send($this->proposal());

        $this->assertSame(OutboundActionStatus::Queued, $action->status);
        $this->assertNotEmpty($this->response($action)['approval_proposal_id']);
        Http::assertNothingSent();
    }

    public function test_team_policy_reject_is_failed(): void
    {
        Http::fake();
        $this->integration('token');
        $this->policyForMediumRisk('reject');

        $action = $this->send($this->proposal());

        $this->assertSame(OutboundActionStatus::Failed, $action->status);
        Http::assertNothingSent();
    }

    /** @param  array<string, mixed>  $overrides */
    private function integration(string $token, array $overrides = [], int $ageInDays = 0): Integration
    {
        $teamId = $overrides['team_id'] ?? $this->team->id;
        $credential = Credential::factory()->create([
            'team_id' => $teamId,
            'slug' => 'github-'.$token,
            'secret_data' => ['access_token' => $token],
        ]);
        /** @var Integration $integration */
        $integration = Integration::factory()->create(array_merge([
            'team_id' => $teamId,
            'driver' => 'github',
            'credential_id' => $credential->id,
        ], $overrides));
        $integration->forceFill(['created_at' => now()->subDays($ageInDays)])->save();

        return $integration;
    }

    private function policyForMediumRisk(string $decision): void
    {
        $this->team->update(['settings' => [
            'action_proposal_policy' => ['low' => 'auto', 'medium' => $decision, 'high' => 'auto'],
        ]]);
    }

    /** @return array<string, mixed> */
    private function response(OutboundAction $action): array
    {
        return (array) $action->getAttribute('response');
    }

    /** @param  array<string, mixed>|null  $target */
    private function proposal(?array $target = null): OutboundProposal
    {
        return OutboundProposal::factory()->create([
            'team_id' => $this->team->id,
            'experiment_id' => null,
            'channel' => OutboundChannel::from('github_issue'),
            'target' => $target ?? ['owner' => 'acme', 'repo' => 'widgets', 'issue_number' => 7, 'project_run_id' => 'run-1'],
            'content' => ['body' => 'Hello'],
        ]);
    }

    private function send(OutboundProposal $proposal): OutboundAction
    {
        return app(GitHubIssueConnector::class)->send($proposal);
    }
}

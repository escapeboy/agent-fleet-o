<?php

namespace Tests\Feature\Domain\Approval;

use App\Domain\Approval\Actions\CreateActionProposalAction;
use App\Domain\Approval\Enums\ActionProposalStatus;
use App\Domain\Approval\Jobs\ReviewActionProposalJob;
use App\Domain\Approval\Jobs\SendActionProposalChatLinksJob;
use App\Domain\Approval\Models\ActionProposal;
use App\Domain\Approval\Services\PasskeyStepUp;
use App\Domain\Outbound\Models\OutboundConnectorConfig;
use App\Domain\Shared\Models\Team;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Mockery;
use Tests\TestCase;

class ActionProposalChatLinksTest extends TestCase
{
    use RefreshDatabase;

    private Team $team;

    protected function setUp(): void
    {
        parent::setUp();
        config(['decision_rubric.enabled' => false]);
        $this->team = Team::factory()->create(['settings' => []]);
    }

    private function create(string $risk = 'low', string $summary = 'Send <b>mail</b> & report'): ActionProposal
    {
        return app(CreateActionProposalAction::class)->execute(
            teamId: $this->team->id,
            targetType: 'tool_call',
            targetId: null,
            summary: $summary,
            payload: ['secret_argument' => 'payload-value'],
            riskLevel: $risk,
        );
    }

    private function proposal(string $risk = 'low', array $overrides = []): ActionProposal
    {
        $proposal = (new ActionProposal)->forceFill(array_merge([
            'team_id' => $this->team->id,
            'target_type' => 'tool_call',
            'summary' => 'Send <b>mail</b> & report',
            'payload' => ['secret_argument' => 'payload-value'],
            'lineage' => [['snippet' => 'lineage-value']],
            'risk_level' => $risk,
            'status' => 'pending',
        ], $overrides));
        $proposal->save();

        return $proposal;
    }

    private function connector(string $channel, array $credentials): void
    {
        OutboundConnectorConfig::withoutGlobalScopes()->create([
            'team_id' => $this->team->id,
            'channel' => $channel,
            'credentials' => $credentials,
            'is_active' => true,
        ]);
    }

    private function allConnectors(array $whatsappExtra = []): void
    {
        $this->connector('slack', ['webhook_url' => 'https://hooks.example.test/team-hook']);
        $this->connector('telegram', ['bot_token' => '123:abc', 'chat_id' => '-10042']);
        $this->connector('discord', ['webhook_url' => 'https://discord.example.test/api/webhooks/1/tok']);
        $this->connector('teams', ['webhook_url' => 'https://teams.example.test/workflow']);
        $this->connector('google_chat', ['webhook_url' => 'https://chat.example.test/v1/spaces/x/messages']);
        $this->connector('whatsapp', array_merge([
            'phone_number_id' => '1234567890',
            'access_token' => 'wa-secret-token',
            'approvals_to' => '15551234567',
        ], $whatsappExtra));
    }

    private function member(string $role): User
    {
        $user = User::factory()->create(['current_team_id' => $this->team->id]);
        $this->team->users()->attach($user, ['role' => $role]);

        return $user;
    }

    private function passkeys(bool $has): void
    {
        $mock = Mockery::mock(PasskeyStepUp::class)->makePartial();
        $mock->shouldReceive('userHasPasskey')->andReturn($has);
        $this->app->instance(PasskeyStepUp::class, $mock);
    }

    /**
     * @return array<string, string> request body (slashes unescaped) keyed by host
     */
    private function sendAndCollect(ActionProposal $proposal): array
    {
        $bodies = [];
        Http::fake(function (Request $request) use (&$bodies) {
            $bodies[(string) parse_url($request->url(), PHP_URL_HOST)] = (string) json_encode($request->data(), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

            return Http::response(['ok' => true]);
        });

        (new SendActionProposalChatLinksJob($proposal->id))->handle();

        return $bodies;
    }

    public function test_job_pushed_once_for_pending_proposal_when_team_opts_in(): void
    {
        Queue::fake();
        $this->team->update(['settings' => ['approval_chat_links' => true]]);

        $proposal = $this->create();

        Queue::assertPushed(SendActionProposalChatLinksJob::class, 1);
        Queue::assertPushed(SendActionProposalChatLinksJob::class, fn ($job) => $job->actionProposalId === $proposal->id);
    }

    public function test_job_not_pushed_when_setting_missing_or_not_true(): void
    {
        Queue::fake();
        $this->create();

        foreach ([false, 'yes'] as $value) {
            $this->team->update(['settings' => ['approval_chat_links' => $value]]);
            $this->create();
        }

        Queue::assertNotPushed(SendActionProposalChatLinksJob::class);
    }

    public function test_job_not_pushed_for_auto_approved_or_auto_rejected_proposals(): void
    {
        Queue::fake();
        $this->team->update(['settings' => ['approval_chat_links' => true]]);
        config(['decision_rubric.enabled' => true]);

        config(['decision_rubric.auto_execute' => ['enabled' => true, 'threshold' => 0]]);
        $this->assertSame(ActionProposalStatus::Approved, $this->create()->status);

        config(['decision_rubric.auto_execute.enabled' => false]);
        config(['decision_rubric.auto_reject' => ['enabled' => true, 'threshold' => 25]]);
        $this->assertSame(ActionProposalStatus::Rejected, $this->create()->status);

        Queue::assertNotPushed(SendActionProposalChatLinksJob::class);
    }

    public function test_job_pushed_only_after_model_review_escalates(): void
    {
        Queue::fake();
        $this->team->update(['settings' => ['approval_chat_links' => true]]);
        $proposal = $this->proposal();

        Queue::assertNotPushed(SendActionProposalChatLinksJob::class);

        (new ReviewActionProposalJob($proposal->id))->failed(new \RuntimeException('down'));

        Queue::assertPushed(SendActionProposalChatLinksJob::class, 1);
    }

    public function test_every_channel_gets_signed_links_and_escaped_summary(): void
    {
        $this->allConnectors();
        $proposal = $this->proposal();

        $bodies = $this->sendAndCollect($proposal);

        $this->assertCount(6, $bodies);
        foreach ($bodies as $host => $body) {
            foreach (['approve', 'reject'] as $decision) {
                $this->assertStringContainsString("/approvals/proposals/{$proposal->id}/chat/{$decision}?", $body, $host);
            }
            $this->assertStringContainsString('signature=', $body, $host);
            $this->assertStringContainsString('expires=', $body, $host);
            $this->assertStringContainsString('Action waiting for approval (low risk)', str_replace('\\', '', $body), $host);
            $this->assertStringContainsString('activeView=actions', $body, $host);
            $this->assertStringNotContainsString('payload-value', $body, $host);
            $this->assertStringNotContainsString('lineage-value', $body, $host);
        }
        $this->assertStringContainsString('Send &lt;b&gt;mail&lt;/b&gt; &amp; report', $bodies['hooks.example.test']);
        $this->assertStringContainsString('Send &lt;b&gt;mail&lt;/b&gt; &amp; report', $bodies['api.telegram.org']);
    }

    public function test_summary_is_limited_to_160_characters(): void
    {
        $this->connector('slack', ['webhook_url' => 'https://hooks.example.test/team-hook']);
        $proposal = $this->proposal(overrides: ['summary' => str_repeat('a', 200)]);

        $body = $this->sendAndCollect($proposal)['hooks.example.test'];

        $this->assertStringContainsString(str_repeat('a', 160).'...', $body);
        $this->assertStringNotContainsString(str_repeat('a', 161), $body);
    }

    public function test_nothing_sent_when_decided_or_expired(): void
    {
        $this->allConnectors();

        $this->assertSame([], $this->sendAndCollect($this->proposal(overrides: ['status' => ActionProposalStatus::Approved])));
        $this->assertSame([], $this->sendAndCollect($this->proposal(overrides: ['expires_at' => now()->subMinute()])));
    }

    public function test_failures_are_logged_under_the_proposal_id(): void
    {
        $this->connector('slack', ['webhook_url' => 'https://hooks.example.test/secret-hook']);
        Http::fake(['*' => Http::response('boom', 500)]);
        $log = Log::spy();
        $proposal = $this->proposal();

        (new SendActionProposalChatLinksJob($proposal->id))->handle();

        $log->shouldHaveReceived('warning')->withArgs(fn (string $message, array $context) => $context === [
            'action_proposal_id' => $proposal->id,
            'channel' => 'slack',
            'error' => 'HTTP 500',
        ])->once();
    }

    public function test_high_risk_with_passkey_member_sends_inbox_link_only(): void
    {
        $this->passkeys(true);
        $this->member('member');
        foreach (['', 'approval_request'] as $template) {
            OutboundConnectorConfig::withoutGlobalScopes()->delete();
            $this->allConnectors(['approvals_template' => $template]);

            foreach (['high', 'critical'] as $risk) {
                $bodies = $this->sendAndCollect($this->proposal($risk));

                $this->assertCount(6, $bodies);
                foreach ($bodies as $host => $body) {
                    $this->assertStringContainsString('activeView=actions', $body, $host);
                    $this->assertStringNotContainsString('/chat/approve', $body, $host);
                    $this->assertStringNotContainsString('/chat/reject', $body, $host);
                }
            }
        }
    }

    public function test_links_kept_for_low_risk_or_when_only_viewers_have_passkeys(): void
    {
        $this->connector('slack', ['webhook_url' => 'https://hooks.example.test/team-hook']);
        $this->passkeys(true);
        $this->member('viewer');

        $this->assertStringContainsString('/chat/approve', $this->sendAndCollect($this->proposal('high'))['hooks.example.test']);

        $this->member('member');

        $this->assertStringContainsString('/chat/approve', $this->sendAndCollect($this->proposal('low'))['hooks.example.test']);
    }

    public function test_job_time_budget_and_no_retries(): void
    {
        $job = new SendActionProposalChatLinksJob('id');

        $this->assertSame(1, $job->tries);
        $this->assertSame(85, $job->timeout);
        $this->assertSame('default', $job->queue);
    }
}

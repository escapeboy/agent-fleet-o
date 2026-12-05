<?php

namespace Tests\Feature\Domain\Approval;

use App\Domain\Approval\Actions\CreateApprovalRequestAction;
use App\Domain\Approval\Enums\ApprovalStatus;
use App\Domain\Approval\Jobs\SendApprovalChatLinksJob;
use App\Domain\Approval\Models\ApprovalRequest;
use App\Domain\Experiment\Models\Experiment;
use App\Domain\Outbound\Models\OutboundConnectorConfig;
use App\Domain\Shared\Models\Team;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class ApprovalChatLinksTest extends TestCase
{
    use RefreshDatabase;

    private Team $team;

    protected function setUp(): void
    {
        parent::setUp();
        $this->team = Team::factory()->create(['settings' => []]);
        config([
            'services.slack.webhook_url' => null,
            'services.telegram.bot_token' => null,
            'services.teams.webhook_url' => null,
            'services.google_chat.webhook_url' => null,
        ]);
    }

    private function approval(array $overrides = []): ApprovalRequest
    {
        return ApprovalRequest::factory()->create(array_merge([
            'team_id' => $this->team->id,
            'experiment_id' => Experiment::factory()->create(['team_id' => $this->team->id])->id,
            'outbound_proposal_id' => null,
            'status' => ApprovalStatus::Pending,
            'context' => ['experiment_title' => 'Launch <b>Q4</b> & promo'],
        ], $overrides));
    }

    private function connector(string $channel, array $credentials, bool $active = true): void
    {
        OutboundConnectorConfig::withoutGlobalScopes()->create([
            'team_id' => $this->team->id,
            'channel' => $channel,
            'credentials' => $credentials,
            'is_active' => $active,
        ]);
    }

    public function test_job_dispatched_only_when_team_opts_in(): void
    {
        Queue::fake();
        $this->team->update(['settings' => ['approval_chat_links' => true]]);
        $experiment = Experiment::factory()->create(['team_id' => $this->team->id]);

        $approval = app(CreateApprovalRequestAction::class)->execute($experiment);

        Queue::assertPushed(SendApprovalChatLinksJob::class, fn ($job) => $job->approvalRequestId === $approval->id);
    }

    public function test_job_not_dispatched_when_setting_missing_or_false(): void
    {
        Queue::fake();
        $experiment = Experiment::factory()->create(['team_id' => $this->team->id]);
        app(CreateApprovalRequestAction::class)->execute($experiment);

        $this->team->update(['settings' => ['approval_chat_links' => false]]);
        app(CreateApprovalRequestAction::class)->execute($experiment);

        Queue::assertNotPushed(SendApprovalChatLinksJob::class);
    }

    public function test_slack_receives_block_kit_buttons_with_signed_links(): void
    {
        Http::fake();
        $this->connector('slack', ['webhook_url' => 'https://hooks.example.test/team-hook']);
        $approval = $this->approval();

        (new SendApprovalChatLinksJob($approval->id))->handle();

        Http::assertSentCount(1);
        Http::assertSent(function (Request $request) use ($approval) {
            if ($request->url() !== 'https://hooks.example.test/team-hook') {
                return false;
            }
            $actions = collect($request['blocks'])->firstWhere('type', 'actions');
            if (! $actions || count($actions['elements']) !== 2) {
                return false;
            }
            [$approve, $reject] = $actions['elements'];

            $section = collect($request['blocks'])->firstWhere('type', 'section');

            return $approve['style'] === 'primary'
                && $reject['style'] === 'danger'
                && str_contains($approve['url'], "/approvals/{$approval->id}/chat/approve")
                && str_contains($reject['url'], "/approvals/{$approval->id}/chat/reject")
                && str_contains($approve['url'], 'signature=')
                && str_contains($reject['url'], 'signature=')
                && str_contains($approve['url'], 'expires=')
                && str_contains($section['text']['text'], 'Launch &lt;b&gt;Q4&lt;/b&gt; &amp; promo');
        });
    }

    public function test_telegram_receives_inline_keyboard_with_signed_links(): void
    {
        Http::fake();
        $this->connector('telegram', ['bot_token' => '123:abc', 'chat_id' => '-10042']);
        $approval = $this->approval();

        (new SendApprovalChatLinksJob($approval->id))->handle();

        Http::assertSentCount(1);
        Http::assertSent(function (Request $request) use ($approval) {
            if ($request->url() !== 'https://api.telegram.org/bot123:abc/sendMessage') {
                return false;
            }
            $buttons = $request['reply_markup']['inline_keyboard'][0] ?? [];

            return $request['chat_id'] === '-10042'
                && $request['parse_mode'] === 'HTML'
                && count($buttons) === 2
                && str_contains($buttons[0]['url'], "/approvals/{$approval->id}/chat/approve")
                && str_contains($buttons[1]['url'], "/approvals/{$approval->id}/chat/reject")
                && str_contains($buttons[0]['url'], 'signature=')
                && str_contains($request['text'], 'Launch &lt;b&gt;Q4&lt;/b&gt; &amp; promo')
                && ! str_contains($request['text'], '<b>Q4</b>');
        });
    }

    public function test_nothing_sent_without_team_config(): void
    {
        Http::fake();
        config([
            'services.slack.webhook_url' => 'https://hooks.example.test/global',
            'services.telegram.bot_token' => '999:global',
        ]);
        $approval = $this->approval();

        (new SendApprovalChatLinksJob($approval->id))->handle();

        Http::assertNothingSent();
    }

    public function test_nothing_sent_when_config_inactive(): void
    {
        Http::fake();
        $this->connector('slack', ['webhook_url' => 'https://hooks.example.test/team-hook'], active: false);
        $this->connector('telegram', ['bot_token' => '123:abc', 'chat_id' => '-10042'], active: false);
        $approval = $this->approval();

        (new SendApprovalChatLinksJob($approval->id))->handle();

        Http::assertNothingSent();
    }

    public function test_nothing_sent_when_approval_not_pending(): void
    {
        Http::fake();
        $this->connector('slack', ['webhook_url' => 'https://hooks.example.test/team-hook']);
        $approval = $this->approval(['status' => ApprovalStatus::Approved]);

        (new SendApprovalChatLinksJob($approval->id))->handle();

        Http::assertNothingSent();
    }

    public function test_other_teams_config_is_not_used(): void
    {
        Http::fake();
        $other = Team::factory()->create();
        OutboundConnectorConfig::withoutGlobalScopes()->create([
            'team_id' => $other->id,
            'channel' => 'slack',
            'credentials' => ['webhook_url' => 'https://hooks.example.test/other'],
            'is_active' => true,
        ]);
        $approval = $this->approval();

        (new SendApprovalChatLinksJob($approval->id))->handle();

        Http::assertNothingSent();
    }

    public function test_slack_failure_does_not_stop_telegram(): void
    {
        Http::fake([
            'hooks.example.test/*' => Http::response('boom', 500),
            'api.telegram.org/*' => Http::response(['ok' => true]),
        ]);
        $this->connector('slack', ['webhook_url' => 'https://hooks.example.test/team-hook']);
        $this->connector('telegram', ['bot_token' => '123:abc', 'chat_id' => '-10042']);
        $approval = $this->approval();

        (new SendApprovalChatLinksJob($approval->id))->handle();

        Http::assertSentCount(2);
    }

    public function test_discord_receives_embed_with_signed_links(): void
    {
        Http::fake();
        $this->connector('discord', ['webhook_url' => 'https://discord.example.test/api/webhooks/1/tok']);
        $approval = $this->approval(['context' => ['experiment_title' => 'Launch *Q4* [promo](x)']]);

        (new SendApprovalChatLinksJob($approval->id))->handle();

        Http::assertSentCount(1);
        Http::assertSent(function (Request $request) use ($approval) {
            if ($request->url() !== 'https://discord.example.test/api/webhooks/1/tok') {
                return false;
            }
            $description = $request['embeds'][0]['description'] ?? '';

            return str_contains($description, "/approvals/{$approval->id}/chat/approve")
                && str_contains($description, "/approvals/{$approval->id}/chat/reject")
                && str_contains($description, 'signature=')
                && str_contains($description, '[Approve](')
                && str_contains($description, '[Reject](')
                && str_contains($description, 'Launch \\*Q4\\* \\[promo\\]\\(x\\)')
                && $request['allowed_mentions'] === ['parse' => []];
        });
    }

    public function test_discord_long_title_and_summary_fit_discord_limits(): void
    {
        Http::fake();
        $this->connector('discord', ['webhook_url' => 'https://discord.example.test/api/webhooks/1/tok']);
        $approval = $this->approval(['context' => [
            'experiment_title' => str_repeat('*', 5000),
            'ai_summary' => ['summary' => str_repeat('_', 10000)],
        ]]);

        (new SendApprovalChatLinksJob($approval->id))->handle();

        Http::assertSentCount(1);
        Http::assertSent(function (Request $request) use ($approval) {
            $description = $request['embeds'][0]['description'] ?? '';

            return mb_strlen($request['content']) <= 2000
                && mb_strlen($description) <= 4096
                && str_contains($description, "/approvals/{$approval->id}/chat/approve")
                && str_contains($description, "/approvals/{$approval->id}/chat/reject");
        });
    }

    public function test_teams_receives_adaptive_card_with_open_url_actions(): void
    {
        Http::fake();
        $this->connector('teams', ['webhook_url' => 'https://teams.example.test/workflow']);
        $approval = $this->approval();

        (new SendApprovalChatLinksJob($approval->id))->handle();

        Http::assertSentCount(1);
        Http::assertSent(function (Request $request) use ($approval) {
            if ($request->url() !== 'https://teams.example.test/workflow' || $request->method() !== 'POST') {
                return false;
            }
            $attachment = $request['attachments'][0] ?? [];
            $actions = collect($attachment['content']['actions'] ?? [])->where('type', 'Action.OpenUrl')->values();
            $approve = $actions->firstWhere('title', 'Approve');
            $reject = $actions->firstWhere('title', 'Reject');
            $titleBlock = $attachment['content']['body'][1] ?? [];

            return ($attachment['contentType'] ?? null) === 'application/vnd.microsoft.card.adaptive'
                && ($titleBlock['type'] ?? null) === 'RichTextBlock'
                && ($titleBlock['inlines'][0]['type'] ?? null) === 'TextRun'
                && ($titleBlock['inlines'][0]['text'] ?? null) === 'Launch <b>Q4</b> & promo'
                && $approve && $reject
                && str_contains($approve['url'], "/approvals/{$approval->id}/chat/approve")
                && str_contains($reject['url'], "/approvals/{$approval->id}/chat/reject")
                && str_contains($approve['url'], 'signature=');
        });
    }

    public function test_google_chat_receives_card_with_signed_buttons(): void
    {
        Http::fake();
        $this->connector('google_chat', ['webhook_url' => 'https://chat.example.test/v1/spaces/x/messages']);
        $approval = $this->approval();

        (new SendApprovalChatLinksJob($approval->id))->handle();

        Http::assertSentCount(1);
        Http::assertSent(function (Request $request) use ($approval) {
            if ($request->url() !== 'https://chat.example.test/v1/spaces/x/messages') {
                return false;
            }
            $widgets = collect($request['cardsV2'][0]['card']['sections'][0]['widgets'] ?? []);
            $buttons = collect($widgets->firstWhere(fn ($w) => isset($w['buttonList']))['buttonList']['buttons'] ?? []);
            $approve = $buttons->firstWhere('text', 'Approve');
            $reject = $buttons->firstWhere('text', 'Reject');
            $paragraph = $widgets->firstWhere(fn ($w) => isset($w['textParagraph']))['textParagraph']['text'] ?? '';

            return $approve && $reject
                && str_contains($approve['onClick']['openLink']['url'], "/approvals/{$approval->id}/chat/approve")
                && str_contains($reject['onClick']['openLink']['url'], "/approvals/{$approval->id}/chat/reject")
                && str_contains($approve['onClick']['openLink']['url'], 'signature=')
                && str_contains($paragraph, 'Launch &lt;b&gt;Q4&lt;/b&gt; &amp; promo')
                && str_contains($request['text'], 'Launch ‹b›Q4‹/b› & promo')
                && ! str_contains($request['text'], '<');
        });
    }

    public function test_new_channels_ignored_when_inactive_or_other_team(): void
    {
        Http::fake();
        config([
            'services.teams.webhook_url' => 'https://teams.example.test/global',
            'services.google_chat.webhook_url' => 'https://chat.example.test/global',
        ]);
        $this->connector('discord', ['webhook_url' => 'https://discord.example.test/inactive'], active: false);
        $this->connector('teams', ['webhook_url' => 'https://teams.example.test/inactive'], active: false);
        $this->connector('google_chat', ['webhook_url' => 'https://chat.example.test/inactive'], active: false);
        $other = Team::factory()->create();
        foreach (['discord', 'teams', 'google_chat'] as $channel) {
            OutboundConnectorConfig::withoutGlobalScopes()->create([
                'team_id' => $other->id,
                'channel' => $channel,
                'credentials' => ['webhook_url' => "https://other.example.test/{$channel}"],
                'is_active' => true,
            ]);
        }
        $approval = $this->approval();

        (new SendApprovalChatLinksJob($approval->id))->handle();

        Http::assertNothingSent();
    }

    public function test_job_time_budget_covers_all_channels_timing_out_and_never_retries(): void
    {
        $job = new SendApprovalChatLinksJob('id');
        $worstCase = SendApprovalChatLinksJob::CHANNEL_COUNT * SendApprovalChatLinksJob::REQUEST_TIMEOUT_SECONDS;

        $this->assertSame(5, SendApprovalChatLinksJob::CHANNEL_COUNT);
        $this->assertGreaterThan($worstCase, $job->timeout);
        $this->assertLessThan((int) config('queue.connections.database.retry_after'), $job->timeout);
        $this->assertSame(1, $job->tries);
    }

    public function test_every_channel_timing_out_is_attempted_once_and_logged(): void
    {
        $attempted = [];
        Http::fake(function (Request $request) use (&$attempted) {
            $attempted[] = parse_url($request->url(), PHP_URL_HOST);
            throw new ConnectionException('cURL error 28: Operation timed out');
        });
        $log = Log::spy();
        $this->connector('slack', ['webhook_url' => 'https://hooks.example.test/team-hook']);
        $this->connector('telegram', ['bot_token' => '123:abc', 'chat_id' => '-10042']);
        $this->connector('discord', ['webhook_url' => 'https://discord.example.test/api/webhooks/1/tok']);
        $this->connector('teams', ['webhook_url' => 'https://teams.example.test/workflow']);
        $this->connector('google_chat', ['webhook_url' => 'https://chat.example.test/v1/spaces/x/messages']);
        $approval = $this->approval();

        (new SendApprovalChatLinksJob($approval->id))->handle();

        $this->assertSame([
            'hooks.example.test',
            'api.telegram.org',
            'discord.example.test',
            'teams.example.test',
            'chat.example.test',
        ], $attempted);
        $log->shouldHaveReceived('warning')
            ->withArgs(fn (string $message, array $context) => $context['error'] === 'ConnectionException')
            ->times(5);
    }

    public function test_new_channel_failure_is_logged_without_webhook_url_and_does_not_stop_others(): void
    {
        Http::fake(function (Request $request) {
            if (str_starts_with($request->url(), 'https://discord.example.test/')) {
                return Http::response('boom', 500);
            }
            if (str_starts_with($request->url(), 'https://teams.example.test/')) {
                throw new ConnectionException('Could not resolve https://teams.example.test/secret-hook');
            }

            return Http::response(['ok' => true]);
        });
        $log = Log::spy();
        $this->connector('discord', ['webhook_url' => 'https://discord.example.test/api/webhooks/1/secret-tok']);
        $this->connector('teams', ['webhook_url' => 'https://teams.example.test/secret-hook']);
        $this->connector('google_chat', ['webhook_url' => 'https://chat.example.test/v1/spaces/x/messages']);
        $approval = $this->approval();

        (new SendApprovalChatLinksJob($approval->id))->handle();

        Http::assertSent(fn (Request $request) => $request->url() === 'https://chat.example.test/v1/spaces/x/messages');

        $log->shouldHaveReceived('warning')->withArgs(function (string $message, array $context) use ($approval) {
            return $message === 'Approval chat link delivery failed'
                && $context['approval_id'] === $approval->id
                && $context['channel'] === 'discord'
                && $context['error'] === 'HTTP 500'
                && ! str_contains(json_encode($context), 'secret');
        })->once();
        $log->shouldHaveReceived('warning')->withArgs(function (string $message, array $context) use ($approval) {
            return $message === 'Approval chat link delivery failed'
                && $context['approval_id'] === $approval->id
                && $context['channel'] === 'teams'
                && $context['error'] === 'ConnectionException'
                && ! str_contains(json_encode($context), 'secret');
        })->once();
    }
}

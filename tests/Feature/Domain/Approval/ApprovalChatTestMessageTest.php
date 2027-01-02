<?php

namespace Tests\Feature\Domain\Approval;

use App\Domain\Approval\Services\ApprovalChatMessenger;
use App\Domain\Outbound\Models\OutboundConnectorConfig;
use App\Domain\Shared\Models\Team;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class ApprovalChatTestMessageTest extends TestCase
{
    use RefreshDatabase;

    private const INBOX = 'https://app.example.test/approvals';

    private const WHATSAPP = [
        'phone_number_id' => '1234567890',
        'access_token' => 'wa-secret-token',
        'approvals_to' => '15551234567',
    ];

    private Team $team;

    protected function setUp(): void
    {
        parent::setUp();
        $this->team = Team::factory()->create(['settings' => []]);
    }

    /**
     * @return array<string, array{string, array<string, string>}>
     */
    public static function channels(): array
    {
        return [
            'slack' => ['slack', ['webhook_url' => 'https://slack.example.test/hook']],
            'telegram' => ['telegram', ['bot_token' => '123:abc', 'chat_id' => '-10042']],
            'discord' => ['discord', ['webhook_url' => 'https://discord.example.test/hook']],
            'teams' => ['teams', ['webhook_url' => 'https://teams.example.test/hook']],
            'google_chat' => ['google_chat', ['webhook_url' => 'https://chat.example.test/hook']],
            'whatsapp' => ['whatsapp', self::WHATSAPP],
            'whatsapp template' => ['whatsapp', self::WHATSAPP + ['approvals_template' => 'approval_request']],
        ];
    }

    /**
     * @param  array<string, mixed>  $credentials
     */
    private function connector(string $channel, array $credentials, ?string $teamId = null): OutboundConnectorConfig
    {
        return OutboundConnectorConfig::withoutGlobalScopes()->create([
            'team_id' => $teamId ?? $this->team->id,
            'channel' => $channel,
            'credentials' => $credentials,
            'is_active' => true,
        ]);
    }

    /**
     * @param  array<string, string>  $credentials
     */
    #[DataProvider('channels')]
    public function test_send_test_posts_one_inbox_only_test_message(string $channel, array $credentials): void
    {
        Http::fake();
        foreach (self::channels() as $name => [$other, $otherCredentials]) {
            if ($name === $other && $other !== $channel) {
                $this->connector($other, $otherCredentials);
            }
        }
        $config = $this->connector($channel, $credentials);

        $result = app(ApprovalChatMessenger::class)->sendTest($this->team->id, $channel, self::INBOX);

        $this->assertSame(['sent' => true, 'ok' => true, 'error' => null], $result);
        Http::assertSentCount(1);
        Http::assertSent(function (Request $request) {
            $payload = (string) json_encode($request->data(), JSON_UNESCAPED_SLASHES);

            return str_contains(strtolower($payload), 'test')
                && str_contains($payload, self::INBOX)
                && ! str_contains($payload, 'Approval needed')
                && ! str_contains($payload, 'Approve')
                && ! str_contains($payload, 'Reject')
                && ! str_contains($payload, '/chat/approve')
                && ! str_contains($payload, '/chat/reject')
                && ! str_contains($payload, 'signature');
        });
        $this->assertSame(
            'succeeded',
            DB::table('outbound_connector_configs')->where('id', $config->id)->value('approval_chat_last_status'),
        );
    }

    public function test_send_test_returns_and_records_a_safe_error(): void
    {
        Http::fake(['*' => Http::response('no', 404)]);
        $config = $this->connector('slack', ['webhook_url' => 'https://slack.example.test/hook']);

        $result = app(ApprovalChatMessenger::class)->sendTest($this->team->id, 'slack', self::INBOX);

        $this->assertSame(['sent' => true, 'ok' => false, 'error' => 'HTTP 404'], $result);
        $this->assertSame(
            'HTTP 404',
            DB::table('outbound_connector_configs')->where('id', $config->id)->value('approval_chat_last_error'),
        );
    }

    public function test_send_test_sends_nothing_without_a_ready_own_connector(): void
    {
        Http::fake();
        $this->connector('slack', ['webhook_url' => 'https://slack.example.test/other'], Team::factory()->create()->id);
        $this->connector('telegram', ['bot_token' => '123:abc']);

        $messenger = app(ApprovalChatMessenger::class);

        foreach (['slack', 'telegram', 'email'] as $channel) {
            $this->assertFalse($messenger->sendTest($this->team->id, $channel, self::INBOX)['sent']);
        }
        Http::assertNothingSent();
    }

    public function test_status_list_reports_readiness_without_credentials(): void
    {
        $this->connector('telegram', ['bot_token' => '123:abc']);
        $this->connector('slack', ['webhook_url' => 'https://slack.example.test/hook']);
        $broken = $this->connector('discord', ['webhook_url' => 'https://discord.example.test/hook']);
        DB::table('outbound_connector_configs')->where('id', $broken->id)->update(['credentials' => 'not-encrypted']);

        $statuses = app(ApprovalChatMessenger::class)->channelStatuses($this->team->id);

        $this->assertSame(['slack', 'telegram', 'discord'], array_column($statuses, 'channel'));
        $this->assertSame([true, false, false], array_column($statuses, 'ready'));
        $this->assertSame(
            ['channel', 'label', 'ready', 'last_status', 'last_error', 'last_at'],
            array_keys($statuses[0]),
        );
    }
}

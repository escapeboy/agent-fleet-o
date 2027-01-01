<?php

namespace Tests\Feature\Domain\Approval;

use App\Domain\Approval\Enums\ApprovalStatus;
use App\Domain\Approval\Jobs\SendApprovalChatLinksJob;
use App\Domain\Approval\Models\ApprovalRequest;
use App\Domain\Experiment\Models\Experiment;
use App\Domain\Outbound\Models\OutboundConnectorConfig;
use App\Domain\Shared\Models\Team;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Tests\TestCase;

class ApprovalChatDeliveryResultTest extends TestCase
{
    use RefreshDatabase;

    private const HOOK = 'https://hooks.example.test/secret-hook';

    private Team $team;

    protected function setUp(): void
    {
        parent::setUp();
        $this->team = Team::factory()->create(['settings' => []]);
    }

    private function approval(): ApprovalRequest
    {
        return ApprovalRequest::factory()->create([
            'team_id' => $this->team->id,
            'experiment_id' => Experiment::factory()->create(['team_id' => $this->team->id])->id,
            'outbound_proposal_id' => null,
            'status' => ApprovalStatus::Pending,
        ]);
    }

    /**
     * @param  array<string, mixed>  $credentials
     */
    private function connector(string $channel, array $credentials): OutboundConnectorConfig
    {
        return OutboundConnectorConfig::withoutGlobalScopes()->create([
            'team_id' => $this->team->id,
            'channel' => $channel,
            'credentials' => $credentials,
            'is_active' => true,
        ]);
    }

    private function row(OutboundConnectorConfig $config): object
    {
        return DB::table('outbound_connector_configs')->where('id', $config->id)->first();
    }

    public function test_successful_send_is_recorded_without_touching_the_rest_of_the_row(): void
    {
        Http::fake();
        $config = $this->connector('slack', ['webhook_url' => self::HOOK]);
        $before = $this->row($config);

        $this->travel(1)->hours();
        (new SendApprovalChatLinksJob($this->approval()->id))->handle();

        $after = $this->row($config);
        $this->assertSame('succeeded', $after->approval_chat_last_status);
        $this->assertNull($after->approval_chat_last_error);
        $this->assertNotNull($after->approval_chat_last_at);
        $this->assertSame($before->credentials, $after->credentials);
        $this->assertSame($before->updated_at, $after->updated_at);
    }

    public function test_http_failure_is_recorded_with_its_status(): void
    {
        Http::fake(['*' => Http::response('no '.self::HOOK, 404)]);
        $config = $this->connector('slack', ['webhook_url' => self::HOOK]);

        (new SendApprovalChatLinksJob($this->approval()->id))->handle();

        $row = $this->row($config);
        $this->assertSame('failed', $row->approval_chat_last_status);
        $this->assertSame('HTTP 404', $row->approval_chat_last_error);
        $this->assertNotNull($row->approval_chat_last_at);
    }

    public function test_connection_failure_records_only_the_exception_type(): void
    {
        Http::fake(fn () => throw new ConnectionException('Could not resolve '.self::HOOK));
        $config = $this->connector('slack', ['webhook_url' => self::HOOK]);

        (new SendApprovalChatLinksJob($this->approval()->id))->handle();

        $row = $this->row($config);
        $this->assertSame('failed', $row->approval_chat_last_status);
        $this->assertSame('ConnectionException', $row->approval_chat_last_error);
    }

    public function test_success_clears_an_earlier_error(): void
    {
        Http::fakeSequence()->push('gone', 404)->push('ok', 200);
        $config = $this->connector('slack', ['webhook_url' => self::HOOK]);

        (new SendApprovalChatLinksJob($this->approval()->id))->handle();
        (new SendApprovalChatLinksJob($this->approval()->id))->handle();

        $row = $this->row($config);
        $this->assertSame('succeeded', $row->approval_chat_last_status);
        $this->assertNull($row->approval_chat_last_error);
    }

    public function test_skipped_channel_records_nothing(): void
    {
        Http::fake();
        $config = $this->connector('telegram', ['bot_token' => '123:abc']);

        (new SendApprovalChatLinksJob($this->approval()->id))->handle();

        Http::assertNothingSent();
        $row = $this->row($config);
        $this->assertNull($row->approval_chat_last_status);
        $this->assertNull($row->approval_chat_last_at);
    }

    public function test_recording_failure_does_not_stop_the_next_channel(): void
    {
        Http::fake();
        $this->connector('slack', ['webhook_url' => self::HOOK]);
        $this->connector('telegram', ['bot_token' => '123:abc', 'chat_id' => '-10042']);
        $approval = $this->approval();
        $log = Log::spy();
        DB::connection()->beforeExecuting(function (string $query): void {
            if (str_starts_with($query, 'update') && str_contains($query, 'approval_chat_last_status')) {
                throw new RuntimeException('cannot write '.self::HOOK);
            }
        });

        (new SendApprovalChatLinksJob($approval->id))->handle();

        Http::assertSentCount(2);
        $log->shouldHaveReceived('warning')->withArgs(
            fn (string $message, array $context) => $context['approval_id'] === $approval->id
                && $context['channel'] === 'slack'
                && array_keys($context) === ['approval_id', 'channel', 'error']
                && ! str_contains((string) json_encode($context), 'secret'),
        )->once();
    }
}

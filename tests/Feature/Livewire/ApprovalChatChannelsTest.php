<?php

namespace Tests\Feature\Livewire;

use App\Domain\Outbound\Models\OutboundConnectorConfig;
use App\Domain\Shared\Enums\TeamRole;
use App\Domain\Shared\Models\Team;
use App\Livewire\Teams\ApprovalChatChannels;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;
use Tests\TestCase;

class ApprovalChatChannelsTest extends TestCase
{
    use RefreshDatabase;

    private const WARNING = 'No channel will receive approvals';

    private Team $team;

    private function loggedIn(TeamRole $role = TeamRole::Owner): void
    {
        $owner = User::factory()->create();
        $this->team = Team::create([
            'name' => 'ChannelTeam',
            'slug' => 'channel-team',
            'owner_id' => $owner->id,
            'settings' => [],
        ]);
        $this->team->users()->attach($owner, ['role' => TeamRole::Owner->value]);

        $user = $owner;
        if ($role !== TeamRole::Owner) {
            $user = User::factory()->create();
            $this->team->users()->attach($user, ['role' => $role->value]);
        }
        $user->update(['current_team_id' => $this->team->id]);
        $this->actingAs($user);
    }

    /**
     * @param  array<string, mixed>  $credentials
     */
    private function connector(string $channel, array $credentials, bool $active = true): OutboundConnectorConfig
    {
        return OutboundConnectorConfig::withoutGlobalScopes()->create([
            'team_id' => $this->team->id,
            'channel' => $channel,
            'credentials' => $credentials,
            'is_active' => $active,
        ]);
    }

    public function test_warns_when_there_is_no_active_connector(): void
    {
        $this->loggedIn();
        $this->connector('slack', ['webhook_url' => 'https://hooks.example.test/x'], active: false);

        Livewire::test(ApprovalChatChannels::class)
            ->assertSee(self::WARNING)
            ->assertDontSee('Send test message');
    }

    public function test_lists_a_ready_connector(): void
    {
        $this->loggedIn();
        $this->connector('slack', ['webhook_url' => 'https://hooks.example.test/secret-hook']);

        Livewire::test(ApprovalChatChannels::class)
            ->assertSee('Slack')
            ->assertSee('Ready')
            ->assertSee('No messages sent yet')
            ->assertSee('Send test message')
            ->assertSee(route('outbound.slack'))
            ->assertDontSee('secret-hook')
            ->assertDontSee(self::WARNING);
    }

    public function test_incomplete_connector_is_marked_and_warned_about(): void
    {
        $this->loggedIn();
        $this->connector('telegram', ['bot_token' => '123:abc']);

        Livewire::test(ApprovalChatChannels::class)
            ->assertSee('Setup incomplete')
            ->assertSee(self::WARNING)
            ->assertDontSee('Send test message');
    }

    public function test_shows_the_last_failure(): void
    {
        $this->loggedIn();
        $config = $this->connector('slack', ['webhook_url' => 'https://hooks.example.test/x']);
        DB::table('outbound_connector_configs')->where('id', $config->id)->update([
            'approval_chat_last_status' => 'failed',
            'approval_chat_last_error' => 'HTTP 404',
            'approval_chat_last_at' => now()->subHour(),
        ]);

        Livewire::test(ApprovalChatChannels::class)
            ->assertSee('Last message failed 1 hour ago: HTTP 404');
    }

    public function test_owner_sends_a_test_message_and_sees_the_result(): void
    {
        Http::fake();
        $this->loggedIn();
        $this->connector('slack', ['webhook_url' => 'https://hooks.example.test/x']);

        Livewire::test(ApprovalChatChannels::class)
            ->call('sendTest', 'slack')
            ->assertSee('Test message sent.')
            ->assertSee('Last message sent');

        Http::assertSentCount(1);
    }

    public function test_viewer_sees_the_list_but_cannot_send(): void
    {
        Http::fake();
        $this->loggedIn(TeamRole::Viewer);
        $this->connector('slack', ['webhook_url' => 'https://hooks.example.test/x']);

        Livewire::test(ApprovalChatChannels::class)
            ->assertSee('Slack')
            ->assertDontSee('Send test message')
            ->call('sendTest', 'slack')
            ->assertForbidden();

        Http::assertNothingSent();
    }

    public function test_unknown_channel_is_rejected(): void
    {
        Http::fake();
        $this->loggedIn();

        Livewire::test(ApprovalChatChannels::class)
            ->call('sendTest', 'email')
            ->assertNotFound();

        Http::assertNothingSent();
    }

    public function test_test_messages_are_limited_to_five_per_minute(): void
    {
        Http::fake();
        $this->loggedIn();
        $this->connector('slack', ['webhook_url' => 'https://hooks.example.test/x']);

        $panel = Livewire::test(ApprovalChatChannels::class);
        foreach (range(1, 6) as $attempt) {
            $panel->call('sendTest', 'slack');
        }

        $panel->assertSee('Too many test messages');
        Http::assertSentCount(5);
    }
}

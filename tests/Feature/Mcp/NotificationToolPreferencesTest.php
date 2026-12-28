<?php

namespace Tests\Feature\Mcp;

use App\Domain\Shared\Models\Team;
use App\Domain\Shared\Models\UserNotification;
use App\Mcp\Tools\Shared\NotificationTool;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Tests\TestCase;

class NotificationToolPreferencesTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private Team $team;

    protected function setUp(): void
    {
        parent::setUp();

        $this->user = User::factory()->create();
        $this->team = Team::factory()->create(['owner_id' => $this->user->id]);
        $this->team->users()->attach($this->user, ['role' => 'owner']);
        $this->user->update(['current_team_id' => $this->team->id]);
        $this->actingAs($this->user);
    }

    /**
     * @param  array<string, mixed>  $arguments
     */
    private function call_tool(array $arguments): Response
    {
        return (new NotificationTool)->handle(new Request($arguments));
    }

    /**
     * @return array<string, mixed>
     */
    private function decode(Response $response): array
    {
        return json_decode((string) $response->content(), true);
    }

    public function test_partial_update_keeps_other_saved_types(): void
    {
        $this->user->update(['notification_preferences' => [
            'usage.alert' => [],
            'budget.exceeded' => ['in_app', 'mail'],
        ]]);

        $result = $this->decode($this->call_tool([
            'action' => 'update_preferences',
            'preferences' => ['budget.exceeded' => ['in_app', 'push'], 'nope.type' => ['mail']],
        ]));

        $saved = $this->user->refresh()->getPreferences();
        $this->assertSame([], $saved['usage.alert']);
        $this->assertSame(['in_app', 'push'], $saved['budget.exceeded']);
        $this->assertTrue($result['success']);
        $this->assertSame(['nope.type'], $result['ignored_types']);
        $this->assertSame(['in_app', 'push'], $result['preferences']['budget.exceeded']);
        $this->assertSame([], $result['preferences']['usage.alert']);
    }

    public function test_empty_channel_list_turns_a_type_off(): void
    {
        $this->call_tool(['action' => 'update_preferences', 'preferences' => ['approval.requested' => []]]);

        $this->assertFalse($this->user->refresh()->prefersChannel('approval.requested', 'in_app'));
    }

    public function test_only_unknown_types_is_an_invalid_argument(): void
    {
        $this->user->update(['notification_preferences' => ['usage.alert' => []]]);

        $response = $this->call_tool([
            'action' => 'update_preferences',
            'preferences' => ['budget_alert' => ['mail']],
        ]);

        $this->assertTrue($response->isError());
        $this->assertStringContainsString('INVALID_ARGUMENT', (string) $response->content());
        $this->assertStringContainsString('budget.exceeded', (string) $response->content());
        $this->assertSame(['usage.alert' => []], $this->user->refresh()->notification_preferences);
    }

    public function test_send_action_never_emails(): void
    {
        Notification::fake();

        foreach ([['user_id' => $this->user->id], []] as $target) {
            $this->call_tool([
                'action' => 'send',
                'type' => 'approval.requested',
                'title' => 'Hello',
                'body' => 'World',
                ...$target,
            ]);
        }

        $this->assertSame(2, UserNotification::withoutGlobalScopes()->where('type', 'approval.requested')->count());
        Notification::assertNothingSent();
    }
}

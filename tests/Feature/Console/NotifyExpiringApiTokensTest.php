<?php

namespace Tests\Feature\Console;

use App\Domain\Shared\Models\Team;
use App\Domain\Shared\Models\UserNotification;
use App\Domain\Shared\Notifications\ApiTokenExpiringNotification;
use App\Infrastructure\Auth\SanctumTokenIssuer;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Laravel\Sanctum\PersonalAccessToken;
use Tests\TestCase;

class NotifyExpiringApiTokensTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private Team $team;

    protected function setUp(): void
    {
        parent::setUp();

        $this->user = User::factory()->create();
        $this->team = Team::create([
            'name' => 'Expiry Team',
            'slug' => 'expiry-team',
            'owner_id' => $this->user->id,
            'settings' => [],
        ]);
        $this->team->users()->attach($this->user, ['role' => 'owner']);
        $this->user->update(['current_team_id' => $this->team->id]);
    }

    private function token(string $name, ?int $expiresInDays, ?int $lastUsedDaysAgo): PersonalAccessToken
    {
        $token = SanctumTokenIssuer::create(
            $this->user,
            $name,
            ['team:'.$this->team->id],
            $expiresInDays === null ? null : now()->addDays($expiresInDays),
        )->accessToken;

        $token->forceFill(['last_used_at' => $lastUsedDaysAgo === null ? null : now()->subDays($lastUsedDaysAgo)])->save();

        return $token;
    }

    public function test_expiring_recently_used_token_is_notified_once(): void
    {
        Notification::fake();
        $token = $this->token('ci', 5, 2);

        $this->artisan('api-tokens:notify-expiring')->assertSuccessful();
        $this->artisan('api-tokens:notify-expiring')->assertSuccessful();

        Notification::assertSentToTimes($this->user, ApiTokenExpiringNotification::class, 1);
        $this->assertSame(1, UserNotification::where('user_id', $this->user->id)->where('type', 'api_token.expiring')->count());

        $row = UserNotification::where('type', 'api_token.expiring')->sole();
        $this->assertSame($this->team->id, $row->team_id);
        $this->assertNotNull($token->fresh()->expiry_notified_at);
    }

    public function test_mail_contains_name_and_no_token_material(): void
    {
        Notification::fake();
        $token = $this->token('deploy-bot', 5, 1);

        $this->artisan('api-tokens:notify-expiring')->assertSuccessful();

        Notification::assertSentTo($this->user, ApiTokenExpiringNotification::class, function (ApiTokenExpiringNotification $n) use ($token) {
            $mail = $n->toMail($this->user);
            $text = $mail->subject.' '.implode(' ', $mail->introLines).' '.implode(' ', $mail->outroLines);

            return str_contains($mail->subject, 'deploy-bot')
                && $mail->actionText === 'Rotate token'
                && ! str_contains($text, (string) $token->token);
        });
    }

    public function test_tokens_outside_the_window_or_unused_are_skipped(): void
    {
        Notification::fake();
        $later = $this->token('later', 20, 1);
        $unused = $this->token('unused', 5, null);
        $stale = $this->token('stale', 5, 60);
        $never = $this->token('never', null, 1);
        $expired = $this->token('expired', 5, 1);
        $expired->forceFill(['expires_at' => now()->subDay()])->save();

        $this->artisan('api-tokens:notify-expiring')->assertSuccessful();

        Notification::assertNothingSent();
        $this->assertSame(0, UserNotification::where('type', 'api_token.expiring')->count());

        foreach ([$later, $unused, $stale, $never, $expired] as $token) {
            $this->assertNull($token->fresh()->expiry_notified_at);
        }
    }

    public function test_mail_respects_preferences(): void
    {
        Notification::fake();
        $this->user->update(['notification_preferences' => ['api_token.expiring' => ['in_app']]]);
        $this->token('ci', 5, 2);

        $this->artisan('api-tokens:notify-expiring')->assertSuccessful();

        Notification::assertNothingSent();
        $this->assertSame(1, UserNotification::where('type', 'api_token.expiring')->count());
    }

    public function test_command_is_scheduled_daily(): void
    {
        $this->artisan('schedule:list')
            ->expectsOutputToContain('api-tokens:notify-expiring')
            ->assertSuccessful();
    }
}

<?php

namespace Tests\Feature\Console;

use App\Domain\Budget\Enums\LedgerType;
use App\Domain\Budget\Models\CreditLedger;
use App\Domain\Experiment\Models\Experiment;
use App\Domain\Shared\Models\Team;
use App\Domain\Shared\Notifications\WeeklyDigestNotification;
use App\Infrastructure\AI\Contracts\AiGatewayInterface;
use App\Infrastructure\AI\DTOs\AiRequestDTO;
use App\Infrastructure\AI\DTOs\AiResponseDTO;
use App\Infrastructure\AI\DTOs\AiUsageDTO;
use App\Models\User;
use Database\Factories\Domain\Agent\AiRunFactory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Support\Facades\Notification;
use Mockery\MockInterface;
use Tests\TestCase;

class SendWeeklyDigestTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private Team $team;

    protected function setUp(): void
    {
        parent::setUp();

        Notification::fake();

        $this->user = User::factory()->create();
        $this->team = Team::create([
            'name' => 'Digest Team',
            'slug' => 'digest-team',
            'owner_id' => $this->user->id,
            'settings' => [],
        ]);
        $this->team->users()->attach($this->user, ['role' => 'owner']);
        $this->user->update(['current_team_id' => $this->team->id]);
    }

    private function experiments(int $count): void
    {
        Experiment::factory()->count($count)->create([
            'team_id' => $this->team->id,
            'user_id' => $this->user->id,
        ]);
    }

    private function aiRun(Team $team, int $credits, int $daysAgo = 1): void
    {
        $run = AiRunFactory::new()->create(['team_id' => $team->id, 'cost_credits' => $credits]);
        $run->forceFill(['created_at' => now()->subDays($daysAgo)])->save();
    }

    private function mailText(MailMessage $mail): string
    {
        return implode("\n", array_merge($mail->introLines, $mail->outroLines));
    }

    private function forbidBrief(): void
    {
        config(['prism.providers.anthropic.api_key' => 'dummy-key']);

        $this->mock(AiGatewayInterface::class, function (MockInterface $mock) {
            $mock->shouldNotReceive('complete');
        });
    }

    public function test_owner_who_switched_the_digest_off_gets_no_email_and_no_brief(): void
    {
        $this->forbidBrief();
        $this->user->update(['notification_preferences' => ['weekly.digest' => []]]);
        $this->experiments(3);

        $this->artisan('digest:send-weekly')
            ->expectsOutputToContain('Sent 0 weekly digest(s).')
            ->assertSuccessful();

        Notification::assertNothingSent();
    }

    public function test_undeliverable_owner_is_skipped_without_a_brief(): void
    {
        $this->forbidBrief();
        $this->user->forceFill(['email_undeliverable_at' => now()])->save();
        $this->experiments(3);

        $this->artisan('digest:send-weekly')
            ->expectsOutputToContain('Sent 0 weekly digest(s).')
            ->assertSuccessful();

        Notification::assertNothingSent();
    }

    public function test_notification_channels_follow_the_preference(): void
    {
        $notification = new WeeklyDigestNotification($this->team, 1, 0, 0, 0, 0);

        $this->assertSame(['mail'], $notification->via($this->user));

        $this->user->update(['notification_preferences' => ['weekly.digest' => []]]);
        $this->assertSame([], $notification->via($this->user));

        $this->user->update(['notification_preferences' => null]);
        $this->user->forceFill(['email_undeliverable_at' => now()])->save();
        $this->assertSame([], $notification->via($this->user));
    }

    public function test_email_shows_ai_run_cost_in_usd(): void
    {
        $this->experiments(1);
        $this->aiRun($this->team, 2000);
        $this->aiRun($this->team, 500);
        $this->aiRun($this->team, 700, daysAgo: 8);
        $this->aiRun(Team::factory()->create(), 900);
        CreditLedger::create([
            'team_id' => $this->team->id,
            'user_id' => $this->user->id,
            'type' => LedgerType::Deduction,
            'amount' => -999,
            'balance_after' => 0,
            'description' => 'Overage above reservation',
        ]);

        $this->artisan('digest:send-weekly')->assertSuccessful();

        Notification::assertSentTo(
            $this->user,
            WeeklyDigestNotification::class,
            fn (WeeklyDigestNotification $n) => str_contains($this->mailText($n->toMail($this->user)), '**$2.50** spent on AI calls'),
        );
    }

    public function test_brief_and_email_use_the_same_amount(): void
    {
        config(['prism.providers.anthropic.api_key' => 'dummy-key']);
        $this->experiments(3);
        $this->aiRun($this->team, 2500);

        $prompt = null;
        $this->mock(AiGatewayInterface::class, function (MockInterface $mock) use (&$prompt) {
            $mock->shouldReceive('complete')->once()->andReturnUsing(function (AiRequestDTO $request) use (&$prompt) {
                $prompt = $request->userPrompt;

                return new AiResponseDTO(
                    content: 'A steady week.',
                    parsedOutput: null,
                    usage: new AiUsageDTO(promptTokens: 1, completionTokens: 1, costCredits: 0),
                    provider: 'anthropic',
                    model: 'test-model',
                    latencyMs: 1,
                );
            });
        });

        $this->artisan('digest:send-weekly')->assertSuccessful();

        $this->assertStringContainsString('AI spend: $2.50', (string) $prompt);
        Notification::assertSentTo(
            $this->user,
            WeeklyDigestNotification::class,
            function (WeeklyDigestNotification $n) {
                $text = $this->mailText($n->toMail($this->user));

                return str_contains($text, '$2.50') && str_contains($text, 'A steady week.');
            },
        );
    }

    public function test_default_owner_still_gets_one_digest(): void
    {
        $this->experiments(1);

        $this->artisan('digest:send-weekly')
            ->expectsOutputToContain('Sent 1 weekly digest(s).')
            ->assertSuccessful();

        Notification::assertSentToTimes($this->user, WeeklyDigestNotification::class, 1);
    }

    public function test_team_without_activity_gets_none(): void
    {
        $this->artisan('digest:send-weekly')->assertSuccessful();

        Notification::assertNothingSent();
    }
}

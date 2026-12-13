<?php

namespace Tests\Feature\Infrastructure\AI;

use App\Domain\Budget\Services\CostCalculator;
use App\Domain\Shared\Models\Team;
use App\Domain\Shared\Models\TeamProviderCredential;
use App\Domain\Shared\Models\UserNotification;
use App\Domain\Shared\Notifications\ProviderKeyRejectedNotification;
use App\Infrastructure\AI\DTOs\AiRequestDTO;
use App\Infrastructure\AI\Exceptions\ProviderKeyRejectedException;
use App\Infrastructure\AI\Gateways\PrismAiGateway;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Prism\Prism\Facades\Tool;
use Tests\TestCase;
use Throwable;

class PrismAiGatewayRejectedKeyTest extends TestCase
{
    use RefreshDatabase;

    private Team $team;

    private User $owner;

    private User $admin;

    private User $member;

    private User $viewer;

    protected function setUp(): void
    {
        parent::setUp();

        Queue::fake();
        Notification::fake();

        $this->owner = User::factory()->create();
        $this->admin = User::factory()->create();
        $this->member = User::factory()->create();
        $this->viewer = User::factory()->create();

        $this->team = Team::create([
            'name' => 'Rejected Key Team',
            'slug' => 'rejected-key-team',
            'owner_id' => $this->owner->id,
            'settings' => [],
        ]);
        $this->team->users()->attach($this->owner, ['role' => 'owner']);
        $this->team->users()->attach($this->admin, ['role' => 'admin']);
        $this->team->users()->attach($this->member, ['role' => 'member']);
        $this->team->users()->attach($this->viewer, ['role' => 'viewer']);

        config(['services.platform_api_keys.openai' => 'platform-test-key']);
    }

    private function fakeStatus(int $status): void
    {
        Http::fake(['*' => Http::response([
            'error' => [
                'message' => $status === 401 ? 'Incorrect API key provided' : 'The server had an error',
                'type' => $status === 401 ? 'invalid_request_error' : 'server_error',
            ],
        ], $status)]);
    }

    private function teamCredential(): TeamProviderCredential
    {
        return TeamProviderCredential::create([
            'team_id' => $this->team->id,
            'provider' => 'openai',
            'name' => 'OpenAI',
            'credentials' => ['api_key' => 'sk-team-test-key-1234'],
            'is_active' => true,
        ]);
    }

    private function request(?string $override = null): AiRequestDTO
    {
        return new AiRequestDTO(
            provider: 'openai',
            model: 'gpt-4o-mini',
            systemPrompt: 'sys',
            userPrompt: 'user',
            maxTokens: 256,
            teamId: $this->team->id,
            tools: [Tool::as('ping')->for('Ping')->using(fn (): string => 'pong')],
            providerCredentialOverride: $override,
        );
    }

    private function streamAndCatch(AiRequestDTO $request): Throwable
    {
        try {
            (new PrismAiGateway(new CostCalculator))->stream($request);
        } catch (Throwable $e) {
            return $e;
        }

        $this->fail('Expected the gateway call to throw.');
    }

    private function rejectedNotificationRows(): int
    {
        return UserNotification::withoutGlobalScopes()->where('type', 'provider_key.rejected')->count();
    }

    public function test_401_on_team_key_marks_it_rejected_and_throws_specific_exception(): void
    {
        $credential = $this->teamCredential();
        $this->fakeStatus(401);

        $e = $this->streamAndCatch($this->request());

        $this->assertInstanceOf(ProviderKeyRejectedException::class, $e);
        $this->assertStringContainsString('OpenAI API key was rejected', $e->getMessage());
        $this->assertNotNull($e->getPrevious());

        $credential->refresh();
        $this->assertNotNull($credential->rejected_at);
        $this->assertTrue($credential->isRejected());
        $this->assertStringContainsString('HTTP 401', (string) $credential->rejected_reason);
        $this->assertStringNotContainsString('Incorrect API key', (string) $credential->rejected_reason);
        $this->assertTrue($credential->is_active);
    }

    public function test_owner_and_admin_are_alerted_once(): void
    {
        $this->teamCredential();
        $this->fakeStatus(401);

        $this->streamAndCatch($this->request());

        Notification::assertSentTo([$this->owner, $this->admin], ProviderKeyRejectedNotification::class);
        Notification::assertNotSentTo([$this->member, $this->viewer], ProviderKeyRejectedNotification::class);
        Notification::assertSentTimes(ProviderKeyRejectedNotification::class, 2);

        foreach ([$this->owner, $this->admin] as $user) {
            $this->assertSame(1, UserNotification::withoutGlobalScopes()
                ->where('type', 'provider_key.rejected')->where('user_id', $user->id)->count());
        }
        $this->assertSame(2, $this->rejectedNotificationRows());

        // A second 401 sends nothing more.
        $e = $this->streamAndCatch($this->request());
        $this->assertInstanceOf(ProviderKeyRejectedException::class, $e);
        Notification::assertSentTimes(ProviderKeyRejectedNotification::class, 2);
        $this->assertSame(2, $this->rejectedNotificationRows());
    }

    public function test_401_on_platform_key_marks_nothing_and_rethrows_original(): void
    {
        $this->fakeStatus(401);

        $e = $this->streamAndCatch($this->request());

        $this->assertNotInstanceOf(ProviderKeyRejectedException::class, $e);
        Notification::assertNothingSent();
        $this->assertSame(0, $this->rejectedNotificationRows());
    }

    public function test_401_on_request_override_marks_nothing(): void
    {
        $credential = $this->teamCredential();
        $this->fakeStatus(401);

        $e = $this->streamAndCatch($this->request(override: 'sk-override-test-key'));

        $this->assertNotInstanceOf(ProviderKeyRejectedException::class, $e);
        $this->assertNull($credential->refresh()->rejected_at);
        Notification::assertNothingSent();
        $this->assertSame(0, $this->rejectedNotificationRows());
    }

    public function test_500_on_team_key_marks_nothing(): void
    {
        $credential = $this->teamCredential();
        $this->fakeStatus(500);

        $e = $this->streamAndCatch($this->request());

        $this->assertNotInstanceOf(ProviderKeyRejectedException::class, $e);
        $this->assertNull($credential->refresh()->rejected_at);
        Notification::assertNothingSent();
    }

    private function rejectedTeamCredential(): TeamProviderCredential
    {
        $credential = $this->teamCredential();
        $credential->forceFill([
            'rejected_at' => now(),
            'rejected_reason' => 'Provider returned HTTP 401',
        ])->save();

        $this->assertTrue($credential->refresh()->isRejected());

        return $credential;
    }

    public function test_rejected_team_key_fails_fast_without_http_call(): void
    {
        $this->rejectedTeamCredential();
        $this->fakeStatus(401);

        $e = $this->streamAndCatch($this->request());

        $this->assertInstanceOf(ProviderKeyRejectedException::class, $e);
        $this->assertStringContainsString('OpenAI API key was rejected', $e->getMessage());
        Http::assertNothingSent();
    }

    public function test_rejected_team_key_fails_fast_on_complete(): void
    {
        $this->rejectedTeamCredential();
        $this->fakeStatus(401);

        $caught = null;
        try {
            (new PrismAiGateway(new CostCalculator))->complete($this->request());
        } catch (Throwable $e) {
            $caught = $e;
        }

        $this->assertInstanceOf(ProviderKeyRejectedException::class, $caught);
        Http::assertNothingSent();
    }

    public function test_rejected_team_key_does_not_fall_back_to_platform_key(): void
    {
        $this->rejectedTeamCredential();
        $this->fakeStatus(500);

        $e = $this->streamAndCatch($this->request());

        $this->assertInstanceOf(ProviderKeyRejectedException::class, $e);
        Http::assertNothingSent();
    }

    public function test_fail_fast_sends_no_new_alert(): void
    {
        $this->rejectedTeamCredential();
        $this->fakeStatus(401);

        $e = $this->streamAndCatch($this->request());

        $this->assertInstanceOf(ProviderKeyRejectedException::class, $e);
        Notification::assertNotSentTo([$this->owner, $this->admin], ProviderKeyRejectedNotification::class);
        $this->assertSame(0, $this->rejectedNotificationRows());
    }

    public function test_updating_rejected_key_unblocks_calls(): void
    {
        $credential = $this->rejectedTeamCredential();

        $credential->update(['credentials' => ['api_key' => 'sk-new-test-key']]);
        $this->assertNull($credential->refresh()->rejected_at);

        $this->fakeStatus(500);

        $e = $this->streamAndCatch($this->request());

        $this->assertNotInstanceOf(ProviderKeyRejectedException::class, $e);
        Http::assertSent(fn ($request): bool => $request->hasHeader('Authorization', 'Bearer sk-new-test-key'));
    }
}

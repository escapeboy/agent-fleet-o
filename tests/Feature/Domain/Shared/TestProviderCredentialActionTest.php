<?php

namespace Tests\Feature\Domain\Shared;

use App\Domain\Shared\Actions\TestProviderCredentialAction;
use App\Domain\Shared\Enums\TeamRole;
use App\Domain\Shared\Models\Team;
use App\Domain\Shared\Models\TeamProviderCredential;
use App\Domain\Shared\Models\UserNotification;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class TestProviderCredentialActionTest extends TestCase
{
    use RefreshDatabase;

    private const KEY = 'sk-test-retest-key-0000';

    private Team $team;

    protected function setUp(): void
    {
        parent::setUp();

        $user = User::factory()->create();
        $this->team = Team::create([
            'name' => 'Retest Team',
            'slug' => 'retest-team',
            'owner_id' => $user->id,
            'settings' => [],
        ]);
        $this->team->users()->attach($user->id, ['role' => TeamRole::Owner->value]);
    }

    private function credential(bool $rejected): TeamProviderCredential
    {
        $credential = TeamProviderCredential::create([
            'team_id' => $this->team->id,
            'provider' => 'openai',
            'name' => 'OpenAI',
            'credentials' => ['api_key' => self::KEY],
            'is_active' => true,
        ]);

        if ($rejected) {
            TeamProviderCredential::whereKey($credential->id)->update([
                'rejected_at' => now(),
                'rejected_reason' => 'The provider rejected this key (HTTP 401) on 2026-12-08.',
            ]);
        }

        return $credential->refresh();
    }

    public function test_valid_result_clears_rejected_mark(): void
    {
        Http::fake(['api.openai.com/*' => Http::response(['data' => []], 200)]);
        $credential = $this->credential(true);

        $result = app(TestProviderCredentialAction::class)->execute($credential);

        $this->assertSame('valid', $result['status']);
        $fresh = $credential->fresh();
        $this->assertNull($fresh->rejected_at);
        $this->assertNull($fresh->rejected_reason);
        $this->assertSame(['api_key' => self::KEY], $fresh->credentials);
    }

    public function test_invalid_result_marks_rejected_and_alerts_owner_once(): void
    {
        Http::fake(['api.openai.com/*' => Http::response(['error' => 'bad'], 401)]);
        $credential = $this->credential(false);

        $result = app(TestProviderCredentialAction::class)->execute($credential);

        $this->assertSame('invalid', $result['status']);
        $fresh = $credential->fresh();
        $this->assertNotNull($fresh->rejected_at);
        $this->assertNotNull($fresh->rejected_reason);
        $this->assertSame(1, UserNotification::withoutGlobalScopes()
            ->where('type', 'provider_key.rejected')->count());
    }

    public function test_unreachable_result_keeps_rejected_state(): void
    {
        Http::fake(fn () => throw new ConnectionException('down'));

        $clean = $this->credential(false);
        $this->assertSame('unreachable', app(TestProviderCredentialAction::class)->execute($clean)['status']);
        $this->assertNull($clean->fresh()->rejected_at);

        $clean->delete();

        $rejected = $this->credential(true);
        $this->assertSame('unreachable', app(TestProviderCredentialAction::class)->execute($rejected)['status']);
        $this->assertNotNull($rejected->fresh()->rejected_at);
    }

    public function test_message_never_contains_the_key(): void
    {
        $credential = $this->credential(false);

        foreach ([200, 401] as $status) {
            Http::fake(['api.openai.com/*' => Http::response(['error' => self::KEY], $status)]);
            $result = app(TestProviderCredentialAction::class)->execute($credential->fresh());
            $this->assertStringNotContainsString(self::KEY, $result['message']);
        }
    }
}

<?php

namespace Tests\Feature\Mcp;

use App\Domain\Shared\Models\Team;
use App\Mcp\Tools\Shared\ApiTokenManageTool;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Sanctum\PersonalAccessToken;
use Tests\TestCase;

class ApiTokenManageToolLifetimeTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();

        $this->user = User::factory()->create();
        $team = Team::create([
            'name' => 'Token Team',
            'slug' => 'token-team',
            'owner_id' => $this->user->id,
            'settings' => [],
        ]);
        $team->users()->attach($this->user, ['role' => 'owner']);
        $this->user->update(['current_team_id' => $team->id]);
        $this->actingAs($this->user);
    }

    private function decode(Response $response): array
    {
        return json_decode((string) $response->content(), true);
    }

    private function create(array $args): Response
    {
        return (new ApiTokenManageTool)->handle(new Request(['action' => 'create', 'name' => 'mcp-token', ...$args]));
    }

    private function stored(array $data): PersonalAccessToken
    {
        return PersonalAccessToken::findOrFail($data['token_id']);
    }

    public function test_expires_in_days_sets_expiry(): void
    {
        $response = $this->create(['expires_in_days' => 7]);
        $this->assertFalse($response->isError(), (string) $response->content());

        $data = $this->decode($response);
        $this->assertEqualsWithDelta(now()->addDays(7)->getTimestamp(), strtotime($data['expires_at']), 60);
        $this->assertFalse($data['never_expires']);
        $this->assertEqualsWithDelta(now()->addDays(7)->getTimestamp(), $this->stored($data)->expires_at->getTimestamp(), 60);
    }

    public function test_never_expires_stores_null(): void
    {
        $response = $this->create(['never_expires' => true]);
        $this->assertFalse($response->isError(), (string) $response->content());

        $data = $this->decode($response);
        $this->assertNull($data['expires_at']);
        $this->assertTrue($data['never_expires']);
        $this->assertNull($this->stored($data)->expires_at);
    }

    public function test_default_is_ninety_days(): void
    {
        $data = $this->decode($this->create([]));

        $this->assertEqualsWithDelta(now()->addDays(90)->getTimestamp(), strtotime($data['expires_at']), 60);
        $this->assertEqualsWithDelta(now()->addDays(90)->getTimestamp(), $this->stored($data)->expires_at->getTimestamp(), 60);
    }

    public function test_invalid_lifetime_is_rejected_without_creating_a_token(): void
    {
        $this->assertTrue($this->create(['expires_in_days' => 0])->isError());
        $this->assertTrue($this->create(['expires_in_days' => -5])->isError());
        $this->assertTrue($this->create(['expires_in_days' => 99999])->isError());

        $this->assertSame(0, $this->user->sanctumTokens()->count());
    }

    public function test_list_includes_never_expires(): void
    {
        $this->create(['never_expires' => true]);
        $this->create(['expires_in_days' => 7]);

        $tokens = $this->decode((new ApiTokenManageTool)->handle(new Request(['action' => 'list'])))['tokens'];
        $flags = array_column($tokens, 'never_expires');
        sort($flags);

        $this->assertSame([false, true], $flags);
    }
}

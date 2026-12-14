<?php

namespace Tests\Feature\Mcp;

use App\Domain\Shared\Models\Team;
use App\Infrastructure\Auth\SanctumTokenIssuer;
use App\Mcp\Tools\Shared\ApiTokenManageTool;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Sanctum\PersonalAccessToken;
use Tests\TestCase;

class ApiTokenManageToolRotateTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private Team $team;

    protected function setUp(): void
    {
        parent::setUp();

        $this->user = User::factory()->create();
        $this->team = Team::create([
            'name' => 'Rotate Team',
            'slug' => 'rotate-team',
            'owner_id' => $this->user->id,
            'settings' => [],
        ]);
        $this->team->users()->attach($this->user, ['role' => 'owner']);
        $this->user->update(['current_team_id' => $this->team->id]);
        $this->actingAs($this->user);
    }

    private function rotate(array $args): Response
    {
        return (new ApiTokenManageTool)->handle(new Request(['action' => 'rotate', ...$args]));
    }

    public function test_rotate_replaces_token(): void
    {
        $old = SanctumTokenIssuer::create($this->user, 'mcp', ['team:'.$this->team->id], now()->addDays(90))->accessToken;

        $response = $this->rotate(['token_id' => $old->id]);
        $this->assertFalse($response->isError(), (string) $response->content());

        $data = json_decode((string) $response->content(), true);
        $this->assertTrue($data['success']);
        $this->assertSame($old->id, $data['revoked_token_id']);
        $this->assertNotEmpty($data['token']);
        $this->assertNotNull($data['expires_at']);
        $this->assertStringContainsString('will not be shown again', $data['warning']);

        $new = PersonalAccessToken::findOrFail($data['token_id']);
        $this->assertSame('mcp', $new->name);
        $this->assertSame(['team:'.$this->team->id], $new->abilities);
        $this->assertSame($new->id, PersonalAccessToken::findToken($data['token'])?->id);
        $this->assertEqualsWithDelta(now()->addDays(90)->getTimestamp(), $new->expires_at->getTimestamp(), 120);
        $this->assertNull(PersonalAccessToken::find($old->id));
    }

    public function test_missing_token_id_is_invalid_argument(): void
    {
        $response = $this->rotate([]);

        $this->assertTrue($response->isError());
        $this->assertStringContainsString('token_id is required', (string) $response->content());
    }

    public function test_other_users_token_is_not_found(): void
    {
        $other = User::factory()->create();
        $theirs = SanctumTokenIssuer::create($other, 'theirs', ['team:'.$this->team->id])->accessToken;

        $response = $this->rotate(['token_id' => $theirs->id]);

        $this->assertTrue($response->isError());
        $this->assertNotNull(PersonalAccessToken::find($theirs->id));
        $this->assertSame(1, PersonalAccessToken::where('name', 'theirs')->count());
    }

    public function test_member_cannot_rotate_sentry_fixes_token(): void
    {
        $member = User::factory()->create(['current_team_id' => $this->team->id]);
        $this->team->users()->attach($member, ['role' => 'member']);
        $token = SanctumTokenIssuer::create($member, 'fixer', ['team:'.$this->team->id, 'sentry-fixes'])->accessToken;
        $this->actingAs($member);

        $response = $this->rotate(['token_id' => $token->id]);

        $this->assertTrue($response->isError());
        $this->assertNotNull(PersonalAccessToken::find($token->id));
    }
}

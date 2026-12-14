<?php

namespace Tests\Feature\Mcp;

use App\Domain\Shared\Models\UserSocialAccount;
use App\Mcp\Tools\Profile\ProfileConnectedAccountsTool;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Mcp\Request;
use Tests\TestCase;

class ProfileConnectedAccountsToolTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        $this->user = User::factory()->create();
        $this->actingAs($this->user);
    }

    private function connectedRows(): array
    {
        $response = app(ProfileConnectedAccountsTool::class)->handle(new Request([]));

        $rows = json_decode((string) $response->content(), true);

        return collect($rows)->keyBy('provider')->all();
    }

    public function test_user_without_any_social_account_gets_all_providers_disconnected(): void
    {
        $rows = $this->connectedRows();

        $this->assertCount(5, $rows);
        foreach ($rows as $row) {
            $this->assertFalse($row['connected']);
            $this->assertNull($row['identity']);
            $this->assertNull($row['connected_at']);
        }
    }

    public function test_user_with_only_github_linked_gets_google_disconnected_and_github_connected(): void
    {
        UserSocialAccount::create([
            'user_id' => $this->user->id,
            'provider' => 'github',
            'provider_user_id' => 'gh-123',
            'email' => 'dev@example.com',
        ]);

        $rows = $this->connectedRows();

        $this->assertFalse($rows['google']['connected']);
        $this->assertNull($rows['google']['identity']);
        $this->assertNull($rows['google']['connected_at']);
        $this->assertTrue($rows['github']['connected']);
        $this->assertSame('dev@example.com', $rows['github']['identity']);
        $this->assertNotNull($rows['github']['connected_at']);
    }

    public function test_identity_falls_back_to_name_when_email_missing(): void
    {
        UserSocialAccount::create([
            'user_id' => $this->user->id,
            'provider' => 'google',
            'provider_user_id' => 'g-123',
            'email' => null,
            'name' => 'Jane',
        ]);

        $rows = $this->connectedRows();

        $this->assertTrue($rows['google']['connected']);
        $this->assertSame('Jane', $rows['google']['identity']);
    }
}

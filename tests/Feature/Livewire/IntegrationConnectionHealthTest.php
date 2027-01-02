<?php

namespace Tests\Feature\Livewire;

use App\Domain\Credential\Models\Credential;
use App\Domain\Integration\Enums\IntegrationStatus;
use App\Domain\Integration\Models\Integration;
use App\Domain\Shared\Models\Team;
use App\Livewire\Integrations\IntegrationDetailPage;
use App\Livewire\Integrations\IntegrationListPage;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;
use Tests\TestCase;

class IntegrationConnectionHealthTest extends TestCase
{
    use RefreshDatabase;

    private Team $team;

    protected function setUp(): void
    {
        parent::setUp();

        config(['cache.stores.redis' => ['driver' => 'array']]);
        Cache::forgetDriver('redis');
        config(['integrations.oauth.github.client_id' => 'cid']);
        Http::fake();

        $this->actAs('owner');
    }

    private function actAs(string $role): void
    {
        $user = User::factory()->create();
        $this->team ??= Team::factory()->create(['owner_id' => $user->id]);
        $user->update(['current_team_id' => $this->team->id]);
        $this->team->users()->attach($user, ['role' => $role]);
        $this->actingAs($user);
    }

    /**
     * @param  array<string, mixed>  $secret
     * @param  array<string, mixed>  $attributes
     */
    private function integration(array $secret = ['access_token' => 'a'], array $attributes = []): Integration
    {
        $credential = Credential::factory()->create(['team_id' => $this->team->id, 'secret_data' => $secret]);

        /** @var Integration $integration */
        $integration = Integration::factory()->create(array_merge([
            'team_id' => $this->team->id,
            'driver' => 'github',
            'credential_id' => $credential->id,
            'last_pinged_at' => now(),
        ], $attributes));

        return $integration;
    }

    public function test_list_shows_nothing_extra_for_healthy_connections(): void
    {
        $this->integration();

        Livewire::test(IntegrationListPage::class)
            ->assertDontSee('Expiring soon')
            ->assertDontSee('Reconnect')
            ->assertDontSee('Missing permissions');
    }

    public function test_list_shows_labels_and_reconnect_link_for_affected_connections(): void
    {
        $expiring = $this->integration(['token_expires_at' => now()->addDay()->toIso8601String()]);
        $this->integration(['token_expires_at' => now()->subDay()->toIso8601String()]);
        $this->integration(attributes: ['meta' => ['oauth' => ['granted_scopes' => ['repo']]]]);

        Livewire::test(IntegrationListPage::class)
            ->assertSee('Expiring soon')
            ->assertSee('Reconnect required')
            ->assertSee('Missing permissions')
            ->assertSee('Reconnect')
            ->assertSeeHtml('data-reconnect="'.$expiring->id.'"');
    }

    public function test_list_does_not_duplicate_the_requires_reauth_badge(): void
    {
        $integration = $this->integration(attributes: ['status' => IntegrationStatus::RequiresReauth]);

        Livewire::test(IntegrationListPage::class)
            ->assertSee('Requires Re-authorization')
            ->assertDontSee('Reconnect required')
            ->assertSeeHtml('data-reconnect="'.$integration->id.'"');
    }

    public function test_viewer_sees_the_label_but_no_reconnect_controls(): void
    {
        $integration = $this->integration(['token_expires_at' => now()->subDay()->toIso8601String()]);
        $this->actAs('viewer');

        Livewire::test(IntegrationListPage::class)
            ->assertSee('Reconnect required')
            ->assertDontSeeHtml('data-reconnect=');

        Livewire::test(IntegrationDetailPage::class, ['integration' => $integration])
            ->assertDontSeeHtml('wire:click="reconnect"')
            ->call('reconnect')
            ->assertForbidden();
    }

    public function test_detail_shows_the_expiry_date(): void
    {
        $expiresAt = now()->addDays(2);
        $integration = $this->integration(['token_expires_at' => $expiresAt->toIso8601String()]);

        Livewire::test(IntegrationDetailPage::class, ['integration' => $integration])
            ->assertSee('Expiring soon')
            ->assertSee($expiresAt->format('M j, Y'))
            ->assertSeeHtml('wire:click="reconnect"');
    }

    public function test_detail_shows_the_missing_scopes(): void
    {
        $integration = $this->integration(attributes: ['meta' => ['oauth' => ['granted_scopes' => ['repo']]]]);

        Livewire::test(IntegrationDetailPage::class, ['integration' => $integration])
            ->assertSee('Missing permissions')
            ->assertSee('read:org, read:user')
            ->assertSeeHtml('wire:click="reconnect"');
    }

    public function test_reconnect_binds_the_oauth_state_to_this_integration(): void
    {
        $integration = $this->integration(attributes: ['status' => IntegrationStatus::RequiresReauth]);

        $component = Livewire::test(IntegrationDetailPage::class, ['integration' => $integration])
            ->assertSee('Reconnect required')
            ->call('reconnect');

        $url = (string) ($component->effects['redirect'] ?? '');
        parse_str((string) parse_url($url, PHP_URL_QUERY), $query);
        $state = Cache::store('redis')->get('integration_oauth_state:'.($query['state'] ?? ''));

        $this->assertSame($integration->id, $state['integration_id'] ?? null);
    }
}

<?php

namespace Tests\Feature\Metrics;

use App\Domain\Agent\Models\Agent;
use App\Domain\Experiment\Models\Experiment;
use App\Domain\Shared\Models\Team;
use App\Infrastructure\AI\Models\LlmRequestLog;
use App\Livewire\Metrics\RocsPage;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Tests\TestCase;

class UsageCostExportTest extends TestCase
{
    use RefreshDatabase;

    private const FOCUS_HEADER = [
        'BilledCost', 'BillingCurrency', 'ChargeCategory', 'ChargeDescription',
        'ChargePeriodStart', 'ChargePeriodEnd', 'ConsumedQuantity', 'ConsumedUnit',
        'EffectiveCost', 'ListCost', 'ProviderName', 'PublisherName',
        'ResourceId', 'ResourceName', 'ServiceCategory', 'ServiceName', 'SubAccountId',
        'x_RequestId', 'x_Model', 'x_InputTokens', 'x_OutputTokens', 'x_KeySource',
        'x_ExperimentId', 'x_UserId',
    ];

    private Team $team;

    private User $owner;

    private Agent $agent;

    protected function setUp(): void
    {
        parent::setUp();

        config(['terms.current_version' => 0]);

        $this->owner = User::factory()->create();
        $this->team = Team::factory()->create(['owner_id' => $this->owner->id]);
        $this->owner->forceFill(['current_team_id' => $this->team->id])->save();
        $this->team->users()->attach($this->owner, ['role' => 'owner']);

        $this->agent = Agent::factory()->create(['team_id' => $this->team->id, 'name' => 'Cost Agent']);
    }

    private function teamUser(string $role): User
    {
        $user = User::factory()->create(['current_team_id' => $this->team->id]);
        $this->team->users()->attach($user, ['role' => $role]);

        return $user;
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function log(string $createdAt, array $attributes = []): LlmRequestLog
    {
        $teamId = $attributes['team_id'] ?? $this->team->id;

        $log = new LlmRequestLog;
        $log->forceFill(array_merge([
            'team_id' => $teamId,
            'idempotency_key' => (string) Str::uuid(),
            'agent_id' => $this->agent->id,
            'provider' => 'anthropic',
            'model' => 'claude-test-model',
            'status' => 'completed',
            'input_tokens' => 10,
            'output_tokens' => 5,
            'cost_credits' => 100,
            'created_at' => Carbon::parse($createdAt),
            'completed_at' => Carbon::parse($createdAt)->addSecond(),
        ], $attributes));
        $log->save();

        return $log;
    }

    /**
     * @return list<array<string, string|null>>
     */
    private function rows(string $content): array
    {
        $lines = array_values(array_filter(explode("\n", $content)));
        $header = str_getcsv($lines[0], ',', '"', '');
        $rows = [];
        foreach (array_slice($lines, 1) as $line) {
            $rows[] = array_combine($header, str_getcsv($line, ',', '"', ''));
        }

        return $rows;
    }

    public function test_csv_export_streams_focus_header(): void
    {
        $this->log('2026-03-02 10:00:00');

        $response = $this->actingAs($this->owner)
            ->get(route('usage.export', ['from' => '2026-03-01', 'to' => '2026-03-05']));

        $response->assertOk();
        $this->assertStringStartsWith('text/csv', (string) $response->headers->get('Content-Type'));
        $disposition = (string) $response->headers->get('Content-Disposition');
        $this->assertStringContainsString('attachment', $disposition);
        $this->assertMatchesRegularExpression('/usage-cost-[0-9-]+-to-[0-9-]+\.csv/', $disposition);

        $lines = array_values(array_filter(explode("\n", $response->streamedContent())));
        $this->assertSame(self::FOCUS_HEADER, str_getcsv($lines[0], ',', '"', ''));
        $this->assertCount(2, $lines);
    }

    public function test_row_maps_cost_tokens_and_ids(): void
    {
        config(['llm_pricing.credit_value_usd' => 0.001]);
        $experiment = Experiment::factory()->create(['team_id' => $this->team->id]);

        $log = $this->log('2026-03-02 10:00:00', [
            'cost_credits' => 2500,
            'input_tokens' => 1000,
            'output_tokens' => 200,
            'byok_source' => 'platform',
            'provider' => 'anthropic',
            'model' => 'claude-x-model',
            'experiment_id' => $experiment->id,
            'user_id' => $this->owner->id,
        ]);

        $content = $this->actingAs($this->owner)
            ->get(route('usage.export', ['from' => '2026-03-01', 'to' => '2026-03-05']))
            ->assertOk()
            ->streamedContent();

        $rows = $this->rows($content);
        $this->assertCount(1, $rows);
        $row = $rows[0];

        $this->assertSame('2.5', $row['BilledCost']);
        $this->assertSame('2.5', $row['EffectiveCost']);
        $this->assertSame('2.5', $row['ListCost']);
        $this->assertSame('USD', $row['BillingCurrency']);
        $this->assertSame('Usage', $row['ChargeCategory']);
        $this->assertSame('anthropic/claude-x-model model call', $row['ChargeDescription']);
        $this->assertSame('1200', $row['ConsumedQuantity']);
        $this->assertSame('Tokens', $row['ConsumedUnit']);
        $this->assertSame('anthropic', $row['ProviderName']);
        $this->assertSame('anthropic', $row['PublisherName']);
        $this->assertSame('AI and Machine Learning', $row['ServiceCategory']);
        $this->assertSame('FleetQ', $row['ServiceName']);
        $this->assertSame($this->agent->id, $row['ResourceId']);
        $this->assertSame('Cost Agent', $row['ResourceName']);
        $this->assertSame($this->team->id, $row['SubAccountId']);
        $this->assertSame($log->id, $row['x_RequestId']);
        $this->assertSame('claude-x-model', $row['x_Model']);
        $this->assertSame('1000', $row['x_InputTokens']);
        $this->assertSame('200', $row['x_OutputTokens']);
        $this->assertSame('platform', $row['x_KeySource']);
        $this->assertSame($experiment->id, $row['x_ExperimentId']);
        $this->assertSame($this->owner->id, $row['x_UserId']);
        $this->assertStringStartsWith('2026-03-02T10:00:00', (string) $row['ChargePeriodStart']);
        $this->assertStringStartsWith('2026-03-02T10:00:01', (string) $row['ChargePeriodEnd']);
    }

    public function test_export_excludes_other_teams_and_out_of_range_rows(): void
    {
        $otherTeam = Team::factory()->create();
        $otherAgent = Agent::factory()->create(['team_id' => $otherTeam->id]);

        $this->log('2026-03-03 12:00:00', ['model' => 'model-other-team', 'team_id' => $otherTeam->id, 'agent_id' => $otherAgent->id]);
        $this->log('2026-02-28 23:59:59', ['model' => 'model-before-from']);
        $this->log('2026-03-06 00:00:00', ['model' => 'model-after-to']);
        $this->log('2026-03-01 00:00:00', ['model' => 'model-on-from']);
        $this->log('2026-03-05 23:59:59', ['model' => 'model-on-to']);

        $content = $this->actingAs($this->owner)
            ->get(route('usage.export', ['from' => '2026-03-01', 'to' => '2026-03-05']))
            ->assertOk()
            ->streamedContent();

        $models = array_column($this->rows($content), 'x_Model');
        $this->assertSame(['model-on-from', 'model-on-to'], $models);
    }

    public function test_member_and_viewer_get_403(): void
    {
        $params = ['from' => '2026-03-01', 'to' => '2026-03-05'];

        $this->actingAs($this->teamUser('member'))->get(route('usage.export', $params))->assertForbidden();
        $this->actingAs($this->teamUser('viewer'))->get(route('usage.export', $params))->assertForbidden();
        $this->actingAs($this->teamUser('admin'))->get(route('usage.export', $params))->assertOk();

        $this->app['auth']->forgetGuards();
        $this->get(route('usage.export', $params))->assertRedirect(route('login'));
    }

    public function test_invalid_date_range_returns_422(): void
    {
        $this->actingAs($this->owner);

        $this->getJson(route('usage.export', ['to' => '2026-03-05']))
            ->assertStatus(422)->assertJsonValidationErrors(['from']);
        $this->getJson(route('usage.export', ['from' => '2026/03/01', 'to' => '2026-03-05']))
            ->assertStatus(422)->assertJsonValidationErrors(['from']);
        $this->getJson(route('usage.export', ['from' => '2026-03-01', 'to' => 'not-a-date']))
            ->assertStatus(422)->assertJsonValidationErrors(['to']);
        $this->getJson(route('usage.export', ['from' => '2026-03-05', 'to' => '2026-03-01']))
            ->assertStatus(422)->assertJsonValidationErrors(['to']);
        $this->getJson(route('usage.export', ['from' => '2025-01-01', 'to' => '2026-01-02']))
            ->assertStatus(422)->assertJsonValidationErrors(['to']);

        // Exactly 366 days inclusive is allowed.
        $this->get(route('usage.export', ['from' => '2025-01-01', 'to' => '2026-01-01']))->assertOk();
    }

    public function test_rocs_page_shows_download_link_only_to_owner_admin(): void
    {
        $this->travelTo(Carbon::parse('2026-03-15 12:00:00'));
        $url = route('usage.export', ['from' => '2026-02-15', 'to' => '2026-03-15']);

        $this->actingAs($this->owner);
        Livewire::test(RocsPage::class)->assertSee($url)->assertSee('Download cost CSV');

        $this->actingAs($this->teamUser('member'));
        Livewire::test(RocsPage::class)->assertDontSee('Download cost CSV');
    }
}

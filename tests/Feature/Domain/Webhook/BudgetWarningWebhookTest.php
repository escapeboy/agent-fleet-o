<?php

namespace Tests\Feature\Domain\Webhook;

use App\Domain\Agent\Models\Agent;
use App\Domain\Agent\Models\AgentExecution;
use App\Domain\Budget\Actions\AlertOnMemberSpendThreshold;
use App\Domain\Shared\Models\Team;
use App\Domain\Webhook\Models\WebhookEndpoint;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Illuminate\Support\Testing\Fakes\QueueFake;
use Spatie\WebhookServer\CallWebhookJob;
use Tests\TestCase;

/**
 * budget.warning fires once per period when an agent's credit cap or a
 * member's monthly spend cap crosses the alert threshold.
 */
class BudgetWarningWebhookTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    private Team $team;

    private QueueFake $queue;

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.ssrf.validate_host' => false]);
        $this->queue = Queue::fake();

        $this->owner = User::factory()->create();
        $this->team = Team::create([
            'name' => 'T',
            'slug' => 't-'.Str::lower(Str::random(8)),
            'owner_id' => $this->owner->id,
            'settings' => [],
        ]);
        $this->team->users()->attach($this->owner, ['role' => 'owner']);
        $this->owner->update(['current_team_id' => $this->team->id]);
        $this->actingAs($this->owner);
    }

    /**
     * @param  array<int, string>  $events
     */
    private function endpoint(array $events): WebhookEndpoint
    {
        return WebhookEndpoint::create([
            'team_id' => $this->team->id,
            'name' => 'Partner',
            'url' => 'https://partner.test/hook',
            'secret' => 'shhh',
            'events' => $events,
            'is_active' => true,
            'retry_config' => ['max_retries' => 3],
        ]);
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function sent(): array
    {
        return $this->queue->pushed(CallWebhookJob::class)
            ->map(fn (CallWebhookJob $job): array => ['url' => $job->webhookUrl, ...$job->payload])
            ->values()
            ->all();
    }

    private function dailyAgent(): Agent
    {
        return Agent::factory()->create([
            'team_id' => $this->team->id,
            'owner_user_id' => $this->owner->id,
            'budget_cap_credits' => 100,
            'budget_spent_credits' => 70,
            'budget_period' => 'daily',
            'budget_period_started_at' => Carbon::parse('2026-01-15 00:00:00', 'UTC'),
        ]);
    }

    public function test_agent_crossing_threshold_sends_budget_warning_once(): void
    {
        $this->travelTo(Carbon::parse('2026-01-15 09:00:00', 'UTC'));
        $this->endpoint(['budget.warning']);
        $agent = $this->dailyAgent();

        $agent->recordBudgetSpend(15);
        $agent->recordBudgetSpend(5);

        $sent = $this->sent();
        $this->assertCount(1, $sent);
        $this->assertSame('budget.warning', $sent[0]['event']);
        $this->assertSame('agent', $sent[0]['data']['scope']);
        $this->assertSame($agent->id, $sent[0]['data']['agent_id']);
        $this->assertSame(85, $sent[0]['data']['spent']);
        $this->assertSame(100, $sent[0]['data']['cap']);
        $this->assertSame('daily', $sent[0]['data']['period']);
    }

    public function test_member_crossing_threshold_sends_budget_warning(): void
    {
        $member = User::factory()->create();
        $this->team->users()->attach($member, ['role' => 'member']);
        $member->update(['current_team_id' => $this->team->id]);
        $this->endpoint(['budget.warning']);

        DB::table('team_user')
            ->where('team_id', $this->team->id)
            ->where('user_id', $member->id)
            ->update(['monthly_budget_cap_credits' => 100]);

        $agent = Agent::factory()->create(['team_id' => $this->team->id]);
        AgentExecution::withoutGlobalScopes()->create([
            'agent_id' => $agent->id,
            'team_id' => $this->team->id,
            'status' => 'completed',
            'input' => [],
            'cost_credits' => 85,
            'triggered_by_user_id' => $member->id,
        ]);

        $this->assertTrue(app(AlertOnMemberSpendThreshold::class)->execute($this->team->id, $member->id));

        $sent = $this->sent();
        $this->assertCount(1, $sent);
        $this->assertSame('budget.warning', $sent[0]['event']);
        $this->assertSame('member', $sent[0]['data']['scope']);
        $this->assertSame($member->id, $sent[0]['data']['user_id']);
        $this->assertSame(85, $sent[0]['data']['spent']);
        $this->assertSame(100, $sent[0]['data']['cap']);
        $this->assertSame('monthly', $sent[0]['data']['period']);
        $this->assertArrayNotHasKey('email', $sent[0]['data']);
    }

    public function test_endpoint_not_subscribed_gets_no_budget_warning(): void
    {
        $this->travelTo(Carbon::parse('2026-01-15 09:00:00', 'UTC'));
        $this->endpoint(['approval.pending']);

        $this->dailyAgent()->recordBudgetSpend(15);
        $this->assertCount(0, $this->sent());

        $this->endpoint(['budget.warning']);
        $this->dailyAgent()->recordBudgetSpend(5);
        $this->assertCount(0, $this->sent());
    }
}

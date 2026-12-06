<?php

namespace Tests\Feature\Api\V1;

use App\Domain\Audit\Models\AuditEntry;
use App\Domain\Budget\Enums\LedgerType;
use App\Domain\Budget\Models\CreditLedger;
use App\Domain\Experiment\Models\Experiment;
use App\Domain\Metrics\Models\Metric;
use App\Domain\Webhook\Actions\SendWebhookAction;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Queue;
use Mockery;
use RuntimeException;

/**
 * Non-critical ExperimentTransitioned listeners run after the transition is
 * committed. Their failures must be reported, not turned into a 500.
 */
class ExperimentTransitionResilienceTest extends ApiTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Queue::fake();

        // Seed budget so PauseOnBudgetExceeded does not auto-pause.
        CreditLedger::withoutGlobalScopes()->create([
            'team_id' => $this->team->id,
            'user_id' => $this->user->id,
            'type' => LedgerType::Purchase,
            'amount' => 10000,
            'balance_after' => 10000,
            'description' => 'Seed balance',
            'metadata' => [],
        ]);
    }

    private function makeExperiment(string $status): Experiment
    {
        return Experiment::create([
            'team_id' => $this->team->id,
            'user_id' => $this->user->id,
            'title' => 'Resilience Experiment',
            'thesis' => 'Side effects must not fail transitions',
            'track' => 'growth',
            'status' => $status,
            'constraints' => [],
            'success_criteria' => [],
            'budget_cap_credits' => 10000,
            'budget_spent_credits' => 0,
            'max_iterations' => 10,
            'current_iteration' => 1,
            'max_outbound_count' => 100,
            'outbound_count' => 0,
        ]);
    }

    public function test_metrics_listener_failure_keeps_transition_and_returns_200(): void
    {
        Exceptions::fake();
        Metric::creating(function (): void {
            throw new RuntimeException('metrics store down');
        });

        $this->actingAsApiUser();
        $experiment = $this->makeExperiment('draft');

        $response = $this->postJson("/api/v1/experiments/{$experiment->id}/transition", [
            'status' => 'scoring',
        ]);

        $response->assertOk()->assertJsonPath('data.status', 'scoring');
        $this->assertSame('scoring', $experiment->fresh()?->status->value);
        Exceptions::assertReported(fn (RuntimeException $e) => $e->getMessage() === 'metrics store down');
    }

    public function test_webhook_failure_does_not_fail_transition(): void
    {
        Exceptions::fake();
        $mock = Mockery::mock(SendWebhookAction::class);
        $mock->shouldReceive('execute')->andThrow(new RuntimeException('webhook lookup failed'));
        $this->app->instance(SendWebhookAction::class, $mock);

        $this->actingAsApiUser();
        $experiment = $this->makeExperiment('scoring');

        $response = $this->postJson("/api/v1/experiments/{$experiment->id}/transition", [
            'status' => 'killed',
        ]);

        $response->assertOk()->assertJsonPath('data.status', 'killed');
        $this->assertSame('killed', $experiment->fresh()?->status->value);
        Exceptions::assertReported(fn (RuntimeException $e) => $e->getMessage() === 'webhook lookup failed');
    }

    public function test_audit_listener_failure_does_not_fail_transition(): void
    {
        Exceptions::fake();
        AuditEntry::creating(function (AuditEntry $entry): void {
            if ($entry->getAttribute('event') === 'experiment.transitioned') {
                throw new RuntimeException('audit store down');
            }
        });

        $this->actingAsApiUser();
        $experiment = $this->makeExperiment('draft');

        $response = $this->postJson("/api/v1/experiments/{$experiment->id}/transition", [
            'status' => 'scoring',
        ]);

        $response->assertOk()->assertJsonPath('data.status', 'scoring');
        $this->assertSame('scoring', $experiment->fresh()?->status->value);
        Exceptions::assertReported(fn (RuntimeException $e) => $e->getMessage() === 'audit store down');
    }

    public function test_blocked_transition_still_returns_422(): void
    {
        $this->actingAsApiUser();
        $experiment = $this->makeExperiment('draft');

        $response = $this->postJson("/api/v1/experiments/{$experiment->id}/transition", [
            'status' => 'completed',
        ]);

        $response->assertStatus(422)
            ->assertJsonPath('error', 'invalid_transition')
            ->assertJsonPath('current_status', 'draft');
        $this->assertIsArray($response->json('allowed_transitions'));
    }
}

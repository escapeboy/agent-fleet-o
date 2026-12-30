<?php

namespace Tests\Unit\Domain\Webhook;

use App\Domain\Webhook\Enums\WebhookEvent;
use App\Domain\Webhook\Models\WebhookEndpoint;
use PHPUnit\Framework\TestCase;

class WebhookTest extends TestCase
{
    public function test_webhook_event_enum_has_expected_cases(): void
    {
        $cases = WebhookEvent::cases();

        $this->assertCount(14, $cases);
        $this->assertEquals('crew.execution.completed', WebhookEvent::CrewExecutionCompleted->value);
        $this->assertEquals('Crew Execution Completed', WebhookEvent::CrewExecutionCompleted->label());
        $this->assertFalse(WebhookEvent::CrewExecutionCompleted->requiresExplicitSubscription());
        $this->assertEquals('crew.execution.failed', WebhookEvent::CrewExecutionFailed->value);
        $this->assertEquals('Crew Execution Failed', WebhookEvent::CrewExecutionFailed->label());
        $this->assertFalse(WebhookEvent::CrewExecutionFailed->requiresExplicitSubscription());
        $this->assertEquals('approval.expiring', WebhookEvent::ApprovalExpiring->value);
        $this->assertEquals('Approval Expiring', WebhookEvent::ApprovalExpiring->label());
        $this->assertEquals('experiment.completed', WebhookEvent::ExperimentCompleted->value);
        $this->assertEquals('experiment.failed', WebhookEvent::ExperimentFailed->value);
        $this->assertEquals('project.run.completed', WebhookEvent::ProjectRunCompleted->value);
        $this->assertEquals('project.run.failed', WebhookEvent::ProjectRunFailed->value);
        $this->assertEquals('approval.pending', WebhookEvent::ApprovalPending->value);
        $this->assertEquals('budget.warning', WebhookEvent::BudgetWarning->value);
        $this->assertEquals('agent.session.completed', WebhookEvent::AgentSessionCompleted->value);
        $this->assertEquals('agent.session.failed', WebhookEvent::AgentSessionFailed->value);
        $this->assertEquals('agent.session.cancelled', WebhookEvent::AgentSessionCancelled->value);
        $this->assertEquals('agent.session.needs_input', WebhookEvent::AgentSessionNeedsInput->value);
        $this->assertEquals('audit.entry.created', WebhookEvent::AuditEntryCreated->value);
    }

    public function test_webhook_event_labels(): void
    {
        $this->assertEquals('Experiment Completed', WebhookEvent::ExperimentCompleted->label());
        $this->assertEquals('Budget Warning', WebhookEvent::BudgetWarning->label());
    }

    public function test_subscribes_to_exact_event(): void
    {
        $endpoint = new WebhookEndpoint(['events' => ['experiment.completed', 'experiment.failed']]);

        $this->assertTrue($endpoint->subscribesTo('experiment.completed'));
        $this->assertTrue($endpoint->subscribesTo('experiment.failed'));
        $this->assertFalse($endpoint->subscribesTo('project.run.completed'));
    }

    public function test_subscribes_to_wildcard(): void
    {
        $endpoint = new WebhookEndpoint(['events' => ['*']]);

        $this->assertTrue($endpoint->subscribesTo('experiment.completed'));
        $this->assertTrue($endpoint->subscribesTo('project.run.failed'));
        $this->assertTrue($endpoint->subscribesTo('budget.warning'));
        $this->assertFalse($endpoint->subscribesTo('audit.entry.created'));
    }

    public function test_audit_entry_created_needs_explicit_subscription(): void
    {
        $endpoint = new WebhookEndpoint(['events' => ['*', 'audit.entry.created']]);

        $this->assertTrue($endpoint->subscribesTo('audit.entry.created'));
        $this->assertTrue(WebhookEvent::AuditEntryCreated->requiresExplicitSubscription());
        $this->assertFalse(WebhookEvent::ExperimentCompleted->requiresExplicitSubscription());
    }

    public function test_subscribes_to_empty_events(): void
    {
        $endpoint = new WebhookEndpoint(['events' => []]);

        $this->assertFalse($endpoint->subscribesTo('experiment.completed'));
    }

    public function test_subscribes_to_null_events(): void
    {
        $endpoint = new WebhookEndpoint(['events' => null]);

        $this->assertFalse($endpoint->subscribesTo('experiment.completed'));
    }

    public function test_model_fillable_attributes(): void
    {
        $endpoint = new WebhookEndpoint;
        $fillable = $endpoint->getFillable();

        $this->assertContains('team_id', $fillable);
        $this->assertContains('name', $fillable);
        $this->assertContains('url', $fillable);
        $this->assertContains('secret', $fillable);
        $this->assertContains('events', $fillable);
        $this->assertContains('is_active', $fillable);
        $this->assertContains('headers', $fillable);
        $this->assertContains('retry_config', $fillable);
    }

    public function test_model_casts_events_as_array(): void
    {
        $endpoint = new WebhookEndpoint;
        $casts = $endpoint->getCasts();

        $this->assertEquals('array', $casts['events']);
        $this->assertEquals('array', $casts['headers']);
        $this->assertEquals('array', $casts['retry_config']);
        $this->assertEquals('boolean', $casts['is_active']);
    }
}

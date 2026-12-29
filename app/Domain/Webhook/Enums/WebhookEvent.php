<?php

namespace App\Domain\Webhook\Enums;

enum WebhookEvent: string
{
    case ExperimentCompleted = 'experiment.completed';
    case ExperimentFailed = 'experiment.failed';
    case ProjectRunCompleted = 'project.run.completed';
    case ProjectRunFailed = 'project.run.failed';
    case ApprovalPending = 'approval.pending';
    case ApprovalExpiring = 'approval.expiring';
    case BudgetWarning = 'budget.warning';
    case AgentSessionCompleted = 'agent.session.completed';
    case AgentSessionFailed = 'agent.session.failed';
    case AgentSessionCancelled = 'agent.session.cancelled';
    case AgentSessionNeedsInput = 'agent.session.needs_input';
    case AuditEntryCreated = 'audit.entry.created';
    case CrewExecutionCompleted = 'crew.execution.completed';
    case CrewExecutionFailed = 'crew.execution.failed';

    public function label(): string
    {
        return match ($this) {
            self::ExperimentCompleted => 'Experiment Completed',
            self::ExperimentFailed => 'Experiment Failed',
            self::ProjectRunCompleted => 'Project Run Completed',
            self::ProjectRunFailed => 'Project Run Failed',
            self::ApprovalPending => 'Approval Pending',
            self::ApprovalExpiring => 'Approval Expiring',
            self::BudgetWarning => 'Budget Warning',
            self::AgentSessionCompleted => 'Agent Session Completed',
            self::AgentSessionFailed => 'Agent Session Failed',
            self::AgentSessionCancelled => 'Agent Session Cancelled',
            self::AgentSessionNeedsInput => 'Agent Session Needs Input',
            self::AuditEntryCreated => 'Audit Entry Created (SIEM stream)',
            self::CrewExecutionCompleted => 'Crew Execution Completed',
            self::CrewExecutionFailed => 'Crew Execution Failed',
        };
    }

    /**
     * High-volume events that a '*' subscription does not include; an endpoint
     * must list them by name to receive them.
     */
    public function requiresExplicitSubscription(): bool
    {
        return $this === self::AuditEntryCreated;
    }
}

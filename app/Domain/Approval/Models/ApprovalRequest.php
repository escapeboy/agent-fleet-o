<?php

namespace App\Domain\Approval\Models;

use App\Domain\Approval\Enums\ApprovalMode;
use App\Domain\Approval\Enums\ApprovalStatus;
use App\Domain\Chatbot\Models\ChatbotMessage;
use App\Domain\Credential\Models\Credential;
use App\Domain\Experiment\Models\Experiment;
use App\Domain\Outbound\Models\OutboundProposal;
use App\Domain\Shared\Traits\BelongsToTeam;
use App\Domain\Skill\Models\WorktreeExecution;
use App\Domain\Workflow\Models\WorkflowNode;
use App\Infrastructure\Encryption\Casts\TeamEncryptedString;
use App\Models\User;
use Carbon\CarbonInterface;
use Database\Factories\Domain\Approval\ApprovalRequestFactory;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

class ApprovalRequest extends Model
{
    use BelongsToTeam, HasFactory, HasUuids;

    protected $hidden = [
        'callback_secret',
    ];

    protected $fillable = [
        'team_id',
        'experiment_id',
        'outbound_proposal_id',
        'credential_id',
        'workflow_node_id',
        'reviewed_by',
        'assigned_to',
        'status',
        'required_approvals',
        'rejection_reason',
        'reviewer_notes',
        'context',
        'form_schema',
        'form_response',
        'assignment_policy',
        'expires_at',
        'sla_deadline',
        'escalation_chain',
        'escalation_level',
        'reviewed_at',
        'callback_url',
        'callback_secret',
        'callback_fired_at',
        'callback_status',
        'chatbot_message_id',
        'edited_content',
        'mode',
        'intervention_window_seconds',
        'auto_approved_at',
        'expiry_reminded_at',
    ];

    protected function casts(): array
    {
        return [
            'status' => ApprovalStatus::class,
            'mode' => ApprovalMode::class,
            'required_approvals' => 'integer',
            'intervention_window_seconds' => 'integer',
            'auto_approved_at' => 'datetime',
            'context' => 'array',
            'form_schema' => 'array',
            'form_response' => 'array',
            'escalation_chain' => 'array',
            'escalation_level' => 'integer',
            'expires_at' => 'datetime',
            'sla_deadline' => 'datetime',
            'reviewed_at' => 'datetime',
            'callback_secret' => TeamEncryptedString::class,
            'callback_fired_at' => 'datetime',
            'expiry_reminded_at' => 'datetime',
        ];
    }

    protected static function newFactory()
    {
        return ApprovalRequestFactory::new();
    }

    public function experiment(): BelongsTo
    {
        return $this->belongsTo(Experiment::class);
    }

    public function credential(): BelongsTo
    {
        return $this->belongsTo(Credential::class);
    }

    public function outboundProposal(): BelongsTo
    {
        return $this->belongsTo(OutboundProposal::class);
    }

    public function workflowNode(): BelongsTo
    {
        return $this->belongsTo(WorkflowNode::class);
    }

    public function reviewer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reviewed_by');
    }

    public function assignee(): BelongsTo
    {
        return $this->belongsTo(User::class, 'assigned_to');
    }

    /**
     * The WorktreeExecution that triggered this approval (CodeExecution skill).
     * Inverse of WorktreeExecution::$approval_request_id.
     */
    public function worktreeExecution(): HasOne
    {
        return $this->hasOne(WorktreeExecution::class);
    }

    public function chatbotMessage(): BelongsTo
    {
        return $this->belongsTo(ChatbotMessage::class);
    }

    public function votes(): HasMany
    {
        return $this->hasMany(ApprovalVote::class);
    }

    /**
     * Distinct approve votes recorded so far.
     */
    public function approveVoteCount(): int
    {
        return $this->votes()->where('decision', 'approve')->count();
    }

    /**
     * Whether the recorded approve votes meet the required quorum.
     */
    public function quorumReached(): bool
    {
        return $this->approveVoteCount() >= max(1, (int) $this->required_approvals);
    }

    public function isCredentialReview(): bool
    {
        return $this->credential_id !== null;
    }

    public function isChatbotResponse(): bool
    {
        return $this->chatbot_message_id !== null;
    }

    public function isCodeExecution(): bool
    {
        return $this->worktreeExecution()->exists();
    }

    public function isSecurityReview(): bool
    {
        return ($this->context['type'] ?? null) === 'security_review';
    }

    public function isClarification(): bool
    {
        return ($this->context['type'] ?? null) === 'clarification' && ! empty($this->form_schema);
    }

    /**
     * The person's answers to a clarification, as the text the agent reads.
     */
    public function clarificationAnswer(): string
    {
        $response = (array) $this->getAttribute('form_response');
        $schema = (array) $this->getAttribute('form_schema');
        $fields = array_values(array_filter(
            (array) ($schema['fields'] ?? []),
            fn ($field) => is_array($field) && ! empty($field['name']),
        ));
        $onlyAnswer = count($fields) === 1 && $fields[0]['name'] === 'answer';

        $lines = [];
        $matched = false;
        foreach ($fields as $field) {
            if (! array_key_exists($field['name'], $response)) {
                continue;
            }
            $matched = true;

            $text = $this->answerText($response[$field['name']], $onlyAnswer ? [] : (array) ($field['options'] ?? []));
            if ($text !== '') {
                $label = (string) ($field['label'] ?? '') ?: $field['name'];
                $lines[] = $onlyAnswer ? $text : "{$label}: {$text}";
            }
        }

        if (! $matched) {
            $text = $this->answerText($response['answer'] ?? null);
            if ($text !== '') {
                $lines[] = $text;
            }
        }

        $notes = trim((string) $this->reviewer_notes);
        if ($notes !== '') {
            $lines[] = "Notes: {$notes}";
        }

        return $lines === [] ? 'No specific answer was given.' : implode("\n", $lines);
    }

    /**
     * @param  array<mixed>  $options
     */
    private function answerText(mixed $value, array $options = []): string
    {
        if (is_bool($value)) {
            return $value ? 'Yes' : 'No';
        }

        $labels = array_column($options, 'label', 'value');
        $parts = [];
        foreach (is_array($value) ? $value : [$value] as $item) {
            if (is_scalar($item) && (string) $item !== '') {
                $parts[] = (string) ($labels[(string) $item] ?? $item);
            }
        }

        return implode(', ', $parts);
    }

    public function isHumanTask(): bool
    {
        return ($this->workflow_node_id !== null && ! empty($this->form_schema))
            || $this->isClarification();
    }

    public function isSlaExpired(): bool
    {
        return $this->sla_deadline && $this->sla_deadline->isPast();
    }

    public function hasEscalationLevels(): bool
    {
        return ! empty($this->escalation_chain) && $this->escalation_level < count($this->escalation_chain);
    }

    /**
     * The moment the request is actually lost. A human task with no escalation
     * level left is expired at its SLA deadline, which can precede expires_at.
     */
    public function effectiveDeadline(): ?CarbonInterface
    {
        $expiresAt = $this->getAttribute('expires_at');
        $expiresAt = $expiresAt instanceof CarbonInterface ? $expiresAt : null;
        $slaDeadline = $this->getAttribute('sla_deadline');

        if ($this->getAttribute('workflow_node_id') === null
            || ! $slaDeadline instanceof CarbonInterface
            || $this->hasEscalationLevels()) {
            return $expiresAt;
        }

        return $expiresAt !== null && $expiresAt->lt($slaDeadline) ? $expiresAt : $slaDeadline;
    }
}

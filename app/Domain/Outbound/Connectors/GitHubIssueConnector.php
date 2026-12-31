<?php

namespace App\Domain\Outbound\Connectors;

use App\Domain\Integration\Actions\ExecuteIntegrationActionAction;
use App\Domain\Integration\Enums\IntegrationStatus;
use App\Domain\Integration\Exceptions\IntegrationActionProposedException;
use App\Domain\Integration\Models\Integration;
use App\Domain\Outbound\Contracts\OutboundConnectorInterface;
use App\Domain\Outbound\Enums\OutboundActionStatus;
use App\Domain\Outbound\Models\OutboundAction;
use App\Domain\Outbound\Models\OutboundProposal;

/**
 * Posts a message as a comment on a GitHub issue.
 *
 * Has no connector config of its own: it uses the team's GitHub integration.
 * Target shape: owner, repo, issue_number and optionally project_run_id.
 */
class GitHubIssueConnector implements OutboundConnectorInterface
{
    public function send(OutboundProposal $proposal): OutboundAction
    {
        /** @var array<string, mixed> $target */
        $target = $proposal->target;
        $owner = (string) ($target['owner'] ?? '');
        $repo = (string) ($target['repo'] ?? '');
        $issueNumber = (int) ($target['issue_number'] ?? 0);

        /** @var array<string, mixed> $content */
        $content = $proposal->content;
        $body = (string) ($content['body'] ?? $content['text'] ?? 'No content generated.');

        // Keyed by run, issue and text: a retried or doubly dispatched job does not comment twice,
        // but the new result of a run that was reopened and completed again is still posted.
        $source = $target['project_run_id'] ?? $proposal->id;
        $idempotencyKey = hash('xxh128', "github_issue|{$source}|{$owner}/{$repo}#{$issueNumber}|{$body}");

        $existing = OutboundAction::withoutGlobalScopes()->where('idempotency_key', $idempotencyKey)->first();
        if ($existing) {
            return $existing;
        }

        $action = OutboundAction::withoutGlobalScopes()->create([
            'team_id' => $proposal->team_id,
            'outbound_proposal_id' => $proposal->id,
            'status' => OutboundActionStatus::Sending,
            'idempotency_key' => $idempotencyKey,
            'retry_count' => 0,
        ]);

        try {
            if ($owner === '' || $repo === '' || $issueNumber < 1) {
                throw new \RuntimeException('GitHub issue target is incomplete');
            }

            // withoutGlobalScopes() also removes the soft-delete scope.
            $integration = Integration::withoutGlobalScopes()
                ->where('team_id', $proposal->team_id)
                ->where('driver', 'github')
                ->where('status', IntegrationStatus::Active)
                ->whereNull('deleted_at')
                ->orderBy('created_at')
                ->first();

            if (! $integration) {
                throw new \RuntimeException('GitHub integration not configured: connect GitHub under Integrations.');
            }

            $result = app(ExecuteIntegrationActionAction::class)->execute($integration, 'add_comment', [
                'owner' => $owner,
                'repo' => $repo,
                'issue_number' => $issueNumber,
                'body' => $body,
            ]);

            // The driver returns GitHub's error reply instead of throwing; only a created comment has an id.
            if (is_array($result) && isset($result['id'])) {
                $action->update([
                    'status' => OutboundActionStatus::Sent,
                    'external_id' => (string) $result['id'],
                    'response' => ['id' => $result['id']],
                    'sent_at' => now(),
                ]);
            } else {
                $status = $result['status'] ?? null;

                $this->fail(
                    $action,
                    (string) ($result['message'] ?? 'GitHub did not create the comment'),
                    is_numeric($status) ? (int) $status : null,
                );
            }
        } catch (IntegrationActionProposedException $e) {
            $action->update([
                'status' => OutboundActionStatus::Queued,
                'response' => ['approval_proposal_id' => $e->proposalId],
            ]);
        } catch (\Throwable $e) {
            $this->fail($action, $e->getMessage());
        }

        return $action;
    }

    public function supports(string $channel): bool
    {
        return $channel === 'github_issue';
    }

    private function fail(OutboundAction $action, string $error, ?int $status = null): void
    {
        $response = ['error' => mb_substr((string) preg_replace('/https?:\/\/\S+/i', '[url]', $error), 0, 200)];

        if ($status !== null) {
            $response['status'] = $status;
        }

        $action->update([
            'status' => OutboundActionStatus::Failed,
            'response' => $response,
            'retry_count' => $action->retry_count + 1,
        ]);
    }
}

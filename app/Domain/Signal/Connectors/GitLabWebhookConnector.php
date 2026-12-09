<?php

namespace App\Domain\Signal\Connectors;

use App\Domain\Signal\Actions\IngestSignalAction;
use App\Domain\Signal\Contracts\InputConnectorInterface;
use App\Domain\Signal\Models\Signal;

/**
 * GitLab webhook connector supporting issue, merge request, note (comment)
 * and pipeline events. Works for gitlab.com and self-managed GitLab.
 *
 * Config expects:
 *   'payload'       => array   (raw GitLab webhook body)
 *   'event'         => string  (X-Gitlab-Event header value, used when object_kind is missing)
 *   'team_id'       => string|null
 *   'filter_events' => string[] optional — e.g. ['issue', 'merge_request']
 *   'default_tags'  => string[]
 */
class GitLabWebhookConnector implements InputConnectorInterface
{
    /** Maps X-Gitlab-Event header values to object_kind values. */
    private const EVENT_HEADER_KINDS = [
        'Issue Hook' => 'issue',
        'Confidential Issue Hook' => 'issue',
        'Merge Request Hook' => 'merge_request',
        'Note Hook' => 'note',
        'Confidential Note Hook' => 'note',
        'Pipeline Hook' => 'pipeline',
    ];

    public function __construct(
        private readonly IngestSignalAction $ingestAction,
    ) {}

    /**
     * @return Signal[]
     */
    public function poll(array $config): array
    {
        $payload = $config['payload'] ?? [];

        if (empty($payload) || ! is_array($payload)) {
            return [];
        }

        $kind = (string) ($payload['object_kind'] ?? '');
        if ($kind === '') {
            $kind = self::EVENT_HEADER_KINDS[(string) ($config['event'] ?? '')] ?? '';
        }

        if ($kind === '') {
            return [];
        }

        $filterEvents = $config['filter_events'] ?? [];
        if (! empty($filterEvents) && ! in_array($kind, $filterEvents, true)) {
            return [];
        }

        $signal = match ($kind) {
            'issue' => $this->handleIssue($payload, $config),
            'merge_request' => $this->handleMergeRequest($payload, $config),
            'note' => $this->handleNote($payload, $config),
            'pipeline' => $this->handlePipeline($payload, $config),
            default => null,
        };

        return $signal ? [$signal] : [];
    }

    public function supports(string $driver): bool
    {
        return $driver === 'gitlab';
    }

    /**
     * Validate the GitLab secret token (sent verbatim in X-Gitlab-Token).
     */
    public static function validateToken(string $tokenHeader, string $secret): bool
    {
        if ($tokenHeader === '') {
            return false;
        }

        return hash_equals($secret, $tokenHeader);
    }

    private function handleIssue(array $payload, array $config): ?Signal
    {
        $attrs = $payload['object_attributes'] ?? null;

        if (! is_array($attrs)) {
            return null;
        }

        $action = (string) ($attrs['action'] ?? '');

        $filterActions = $config['filter_actions'] ?? ['open', 'reopen'];
        if (! empty($filterActions) && ! in_array($action, $filterActions, true)) {
            return null;
        }

        $labels = $this->labelTitles($payload['labels'] ?? $attrs['labels'] ?? []);

        $filterLabels = $config['filter_labels'] ?? [];
        if (! empty($filterLabels) && empty(array_intersect($filterLabels, $labels))) {
            return null;
        }

        $project = $this->projectPath($payload);
        $projectId = (string) ($payload['project']['id'] ?? '');
        $iid = (string) ($attrs['iid'] ?? 'unknown');
        $objectId = (string) ($attrs['id'] ?? '');
        $defaultTags = $config['default_tags'] ?? [];

        return $this->ingestAction->execute(
            sourceType: 'gitlab',
            sourceIdentifier: "{$project}#{$iid}",
            payload: [
                'event' => 'issue',
                'action' => $action,
                'title' => $attrs['title'] ?? '',
                'content' => $attrs['description'] ?? '',
                'url' => $attrs['url'] ?? '',
                'iid' => $attrs['iid'] ?? null,
                'project' => $project,
                'state' => $attrs['state'] ?? null,
                'author' => $payload['user']['username'] ?? null,
                'labels' => $labels,
            ],
            tags: array_values(array_unique(
                array_merge(['gitlab', 'issue', 'ticket'], $labels, $defaultTags),
            )),
            sourceNativeId: "issue.{$action}.{$projectId}.{$objectId}",
            teamId: $config['team_id'] ?? null,
        );
    }

    private function handleMergeRequest(array $payload, array $config): ?Signal
    {
        $attrs = $payload['object_attributes'] ?? null;

        if (! is_array($attrs)) {
            return null;
        }

        $action = (string) ($attrs['action'] ?? '');

        $filterActions = $config['filter_actions'] ?? ['open', 'reopen', 'merge'];
        if (! empty($filterActions) && ! in_array($action, $filterActions, true)) {
            return null;
        }

        $project = $this->projectPath($payload);
        $iid = (string) ($attrs['iid'] ?? 'unknown');
        $objectId = (string) ($attrs['id'] ?? '');
        $eventAction = $action === 'merge' ? 'merged' : $action;
        $labels = $this->labelTitles($payload['labels'] ?? $attrs['labels'] ?? []);
        $defaultTags = $config['default_tags'] ?? [];

        return $this->ingestAction->execute(
            sourceType: 'gitlab',
            sourceIdentifier: "{$project}!{$iid}",
            payload: [
                'event' => 'merge_request',
                'action' => $eventAction,
                'title' => $attrs['title'] ?? '',
                'content' => $attrs['description'] ?? '',
                'url' => $attrs['url'] ?? '',
                'iid' => $attrs['iid'] ?? null,
                'project' => $project,
                'state' => $attrs['state'] ?? null,
                'source_branch' => $attrs['source_branch'] ?? null,
                'target_branch' => $attrs['target_branch'] ?? null,
                'author' => $payload['user']['username'] ?? null,
                'labels' => $labels,
            ],
            tags: array_values(array_unique(
                array_merge(['gitlab', 'merge_request', $eventAction], $labels, $defaultTags),
            )),
            sourceNativeId: "merge_request.{$action}.{$objectId}",
            teamId: $config['team_id'] ?? null,
        );
    }

    private function handleNote(array $payload, array $config): ?Signal
    {
        $attrs = $payload['object_attributes'] ?? null;

        if (! is_array($attrs)) {
            return null;
        }

        $noteableType = (string) ($attrs['noteable_type'] ?? '');
        $parent = match ($noteableType) {
            'Issue' => $payload['issue'] ?? [],
            'MergeRequest' => $payload['merge_request'] ?? [],
            default => [],
        };
        $parent = is_array($parent) ? $parent : [];

        $project = $this->projectPath($payload);
        $objectId = (string) ($attrs['id'] ?? '');
        $parentIid = $parent['iid'] ?? null;
        $separator = $noteableType === 'MergeRequest' ? '!' : '#';
        $sourceIdentifier = $parentIid !== null
            ? "{$project}{$separator}{$parentIid}"
            : "{$project}/note/{$objectId}";
        $defaultTags = $config['default_tags'] ?? [];

        return $this->ingestAction->execute(
            sourceType: 'gitlab',
            sourceIdentifier: $sourceIdentifier,
            payload: [
                'event' => 'note',
                'noteable_type' => $noteableType,
                'content' => $attrs['note'] ?? '',
                'url' => $attrs['url'] ?? '',
                'project' => $project,
                'author' => $payload['user']['username'] ?? null,
                'parent_iid' => $parentIid,
                'parent_title' => $parent['title'] ?? null,
            ],
            tags: array_values(array_unique(
                array_merge(['gitlab', 'note'], $defaultTags),
            )),
            sourceNativeId: "note.{$objectId}",
            teamId: $config['team_id'] ?? null,
        );
    }

    private function handlePipeline(array $payload, array $config): ?Signal
    {
        $attrs = $payload['object_attributes'] ?? null;

        if (! is_array($attrs)) {
            return null;
        }

        $status = (string) ($attrs['status'] ?? '');

        $filterStatuses = $config['filter_statuses'] ?? ['failed'];
        if (! empty($filterStatuses) && ! in_array($status, $filterStatuses, true)) {
            return null;
        }

        $project = $this->projectPath($payload);
        $pipelineId = (string) ($attrs['id'] ?? '');
        $defaultTags = $config['default_tags'] ?? [];

        return $this->ingestAction->execute(
            sourceType: 'gitlab',
            sourceIdentifier: "{$project}/pipeline/{$pipelineId}",
            payload: [
                'event' => 'pipeline',
                'status' => $status,
                'ref' => $attrs['ref'] ?? null,
                'sha' => $attrs['sha'] ?? null,
                'pipeline_id' => $attrs['id'] ?? null,
                'url' => $attrs['url'] ?? null,
                'project' => $project,
                'user' => $payload['user']['username'] ?? null,
            ],
            tags: array_values(array_unique(
                array_merge(['gitlab', 'pipeline', $status], $defaultTags),
            )),
            sourceNativeId: "pipeline.{$status}.{$pipelineId}",
            teamId: $config['team_id'] ?? null,
        );
    }

    private function projectPath(array $payload): string
    {
        return (string) ($payload['project']['path_with_namespace'] ?? 'unknown');
    }

    /**
     * @return list<string>
     */
    private function labelTitles(mixed $labels): array
    {
        if (! is_array($labels)) {
            return [];
        }

        $titles = [];
        foreach ($labels as $label) {
            if (is_array($label) && isset($label['title']) && is_string($label['title'])) {
                $titles[] = $label['title'];
            }
        }

        return $titles;
    }
}

<?php

namespace App\Infrastructure\AI\Services;

use App\Infrastructure\AI\Gateways\GitWorkdirSnapshot;

/**
 * Per-job holder for the git changes a local agent run made in its working
 * directory, keyed by agent id. Bound with app()->scoped() so it is flushed
 * between queue jobs.
 *
 * LocalAgentGateway records the diff of each run; one execution can call the
 * gateway more than once (schema retries, resumed-session fallback), so
 * diffs for the same agent id are merged. ExecuteAgentAction pulls the
 * merged result. Only paths and commit shas are held, never file contents.
 */
class LocalRunWorkdirChanges
{
    /** @var array<string, array<string, mixed>> */
    private array $changes = [];

    /**
     * @param  array<string, mixed>  $diff
     */
    public function record(string $agentId, array $diff): void
    {
        if ($diff === []) {
            return;
        }

        $existing = $this->changes[$agentId] ?? [];

        $files = [];
        foreach ([$existing['changed_files'] ?? [], $diff['changed_files'] ?? []] as $list) {
            foreach ($list as $entry) {
                $files[$entry['path']] ??= $entry;
            }
        }
        $commits = array_values(array_unique(array_merge($existing['new_commits'] ?? [], $diff['new_commits'] ?? [])));

        $filesTruncated = ! empty($existing['changed_files_truncated']) || ! empty($diff['changed_files_truncated']);
        $commitsTruncated = ! empty($existing['new_commits_truncated']) || ! empty($diff['new_commits_truncated']);

        $files = array_values($files);
        if (count($files) > GitWorkdirSnapshot::MAX_FILES) {
            $files = array_slice($files, 0, GitWorkdirSnapshot::MAX_FILES);
            $filesTruncated = true;
        }
        if (count($commits) > GitWorkdirSnapshot::MAX_COMMITS) {
            $commits = array_slice($commits, 0, GitWorkdirSnapshot::MAX_COMMITS);
            $commitsTruncated = true;
        }

        $merged = ['changed_files' => $files, 'new_commits' => $commits];
        if ($filesTruncated) {
            $merged['changed_files_truncated'] = true;
        }
        if ($commitsTruncated) {
            $merged['new_commits_truncated'] = true;
        }

        $this->changes[$agentId] = $merged;
    }

    /**
     * @return array<string, mixed>|null
     */
    public function pull(string $agentId): ?array
    {
        $value = $this->changes[$agentId] ?? null;
        unset($this->changes[$agentId]);

        return $value;
    }
}

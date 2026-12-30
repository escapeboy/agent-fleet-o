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

        $merged = self::merge($this->changes[$agentId] ?? null, $diff);
        if ($merged !== null) {
            $this->changes[$agentId] = $merged;
        }
    }

    /**
     * Combine two change sets. A path in both keeps its first position and
     * counts as committed when either set committed it.
     *
     * @param  array<string, mixed>|null  $existing
     * @param  array<string, mixed>|null  $new
     * @return array<string, mixed>|null
     */
    public static function merge(?array $existing, ?array $new): ?array
    {
        $existing ??= [];
        $new ??= [];
        if ($existing === [] && $new === []) {
            return null;
        }

        $files = [];
        foreach ([$existing['changed_files'] ?? [], $new['changed_files'] ?? []] as $list) {
            foreach ($list as $entry) {
                $path = $entry['path'];
                if (! isset($files[$path]) || ($entry['source'] ?? null) === 'commit') {
                    $files[$path] = $entry;
                }
            }
        }
        $commits = array_values(array_unique(array_merge($existing['new_commits'] ?? [], $new['new_commits'] ?? [])));

        $filesTruncated = ! empty($existing['changed_files_truncated']) || ! empty($new['changed_files_truncated']);
        $commitsTruncated = ! empty($existing['new_commits_truncated']) || ! empty($new['new_commits_truncated']);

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

        return $merged;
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

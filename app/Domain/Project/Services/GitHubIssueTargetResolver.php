<?php

namespace App\Domain\Project\Services;

use App\Domain\Project\Models\Project;
use App\Domain\Project\Models\ProjectRun;
use App\Domain\Signal\Models\Signal;

/**
 * Finds the GitHub issue that started a project run.
 *
 * Signal payloads carry text from outsiders, so every value is validated before use.
 */
class GitHubIssueTargetResolver
{
    /** @return array{owner: string, repo: string, issue_number: int, project_run_id: string}|null */
    public function resolve(ProjectRun $run): ?array
    {
        $signalId = $run->getAttribute('signal_id');
        $project = $run->getRelationValue('project');

        if (! $signalId || ! $project instanceof Project) {
            return null;
        }

        $signal = Signal::withoutGlobalScopes()
            ->where('id', $signalId)
            ->where('team_id', $project->getAttribute('team_id'))
            ->first();

        if (! $signal instanceof Signal) {
            return null;
        }

        $payload = $signal->getAttribute('payload');

        if (! is_array($payload) || ! $this->isIssueSignal($signal->getAttribute('source_type'), $payload)) {
            return null;
        }

        $repository = $payload['repository'] ?? null;
        $issue = $payload['issue'] ?? null;
        $fullName = $payload['repo'] ?? (is_array($repository) ? ($repository['full_name'] ?? null) : null);
        $number = $payload['issue_number'] ?? (is_array($issue) ? ($issue['number'] ?? null) : null);

        if (! is_string($fullName) || ! preg_match('#\A([A-Za-z0-9_-]+)/([A-Za-z0-9._-]+)\z#', $fullName, $matches)) {
            return null;
        }

        [, $owner, $repo] = $matches;

        if ($repo === '.' || $repo === '..' || ! is_int($number) || $number < 1) {
            return null;
        }

        return [
            'owner' => $owner,
            'repo' => $repo,
            'issue_number' => $number,
            'project_run_id' => (string) $run->getKey(),
        ];
    }

    /**
     * The event must be exactly "issues": an issue_comment event also carries an issue,
     * and our own comment would then start a run that comments again.
     *
     * @param  array<array-key, mixed>  $payload
     */
    private function isIssueSignal(mixed $sourceType, array $payload): bool
    {
        return match ($sourceType) {
            'github_issues' => true,
            'github' => ($payload['event'] ?? null) === 'issues' || ($payload['github_event'] ?? null) === 'issues',
            default => false,
        };
    }
}

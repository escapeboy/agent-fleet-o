<?php

namespace Tests\Feature\Domain\Project;

use App\Domain\Project\Models\Project;
use App\Domain\Project\Models\ProjectRun;
use App\Domain\Project\Services\GitHubIssueTargetResolver;
use App\Domain\Shared\Models\Team;
use App\Domain\Signal\Models\Signal;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class GitHubIssueTargetResolverTest extends TestCase
{
    use RefreshDatabase;

    /** @return array<string, array{0: string, 1: array<string, mixed>}> */
    public static function issuePayloads(): array
    {
        return [
            'polled issue' => ['github_issues', ['repo' => 'acme/widgets.js', 'issue_number' => 7]],
            'webhook connector' => ['github', ['event' => 'issues', 'repo' => 'acme/widgets.js', 'issue_number' => 7]],
            'raw webhook' => ['github', [
                'github_event' => 'issues',
                'repository' => ['full_name' => 'acme/widgets.js'],
                'issue' => ['number' => 7],
            ]],
        ];
    }

    /** @param  array<string, mixed>  $payload */
    #[DataProvider('issuePayloads')]
    public function test_resolves_issue_from_stored_payload(string $sourceType, array $payload): void
    {
        $run = $this->makeRun($sourceType, $payload);

        $this->assertSame(
            ['owner' => 'acme', 'repo' => 'widgets.js', 'issue_number' => 7, 'project_run_id' => $run->id],
            app(GitHubIssueTargetResolver::class)->resolve($run),
        );
    }

    /** @return array<string, array{0: string, 1: array<string, mixed>}> */
    public static function rejectedPayloads(): array
    {
        $flat = ['repo' => 'acme/widgets', 'issue_number' => 7];

        return [
            'other source' => ['webhook', $flat],
            'issue comment' => ['github', ['github_event' => 'issue_comment'] + $flat],
            'pull request' => ['github', ['event' => 'pull_request'] + $flat],
            'no event' => ['github', $flat],
            'no repo' => ['github_issues', ['issue_number' => 7]],
            'repo not a string' => ['github_issues', ['repo' => ['acme/widgets'], 'issue_number' => 7]],
            'repository not an array' => ['github_issues', ['repository' => 'acme/widgets', 'issue_number' => 7]],
            'extra path segment' => ['github_issues', ['repo' => 'acme/widgets/issues', 'issue_number' => 7]],
            'dot repo' => ['github_issues', ['repo' => 'acme/..', 'issue_number' => 7]],
            'dot owner' => ['github_issues', ['repo' => '../widgets', 'issue_number' => 7]],
            'trailing newline' => ['github_issues', ['repo' => "acme/widgets\n", 'issue_number' => 7]],
            'zero number' => ['github_issues', ['repo' => 'acme/widgets', 'issue_number' => 0]],
            'text number' => ['github_issues', ['repo' => 'acme/widgets', 'issue_number' => '7/comments']],
            'array number' => ['github_issues', ['repo' => 'acme/widgets', 'issue_number' => [7]]],
        ];
    }

    /** @param  array<string, mixed>  $payload */
    #[DataProvider('rejectedPayloads')]
    public function test_returns_null_for_other_payloads(string $sourceType, array $payload): void
    {
        $this->assertNull(app(GitHubIssueTargetResolver::class)->resolve($this->makeRun($sourceType, $payload)));
    }

    public function test_ignores_a_signal_of_another_team(): void
    {
        $run = $this->makeRun('github_issues', ['repo' => 'acme/widgets', 'issue_number' => 7], Team::factory()->create());

        $this->assertNull(app(GitHubIssueTargetResolver::class)->resolve($run));
    }

    /** @param  array<string, mixed>  $payload */
    private function makeRun(string $sourceType, array $payload, ?Team $signalTeam = null): ProjectRun
    {
        $project = Project::factory()->create();
        $signal = Signal::factory()->create([
            'team_id' => $signalTeam !== null ? $signalTeam->id : $project->team_id,
            'experiment_id' => null,
            'source_type' => $sourceType,
            'payload' => $payload,
        ]);

        return ProjectRun::factory()->create([
            'project_id' => $project->id,
            'signal_id' => $signal->id,
        ]);
    }
}

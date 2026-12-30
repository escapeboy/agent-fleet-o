<?php

declare(strict_types=1);

namespace Tests\Feature\Domain\Crew;

use App\Domain\Agent\Models\Agent;
use App\Domain\Approval\Enums\ApprovalStatus;
use App\Domain\Approval\Models\ApprovalRequest;
use App\Domain\Approval\Models\ApprovalVote;
use App\Domain\Crew\Enums\CrewExecutionStatus;
use App\Domain\Crew\Enums\CrewProcessType;
use App\Domain\Crew\Enums\CrewTaskStatus;
use App\Domain\Crew\Models\Crew;
use App\Domain\Crew\Models\CrewExecution;
use App\Domain\Crew\Models\CrewTaskExecution;
use App\Domain\Experiment\Models\Experiment;
use App\Domain\Shared\Models\Team;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

class CrewRunReportTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private Team $team;

    private Agent $agent;

    private Crew $crew;

    protected function setUp(): void
    {
        parent::setUp();

        config(['ai_safety.redact_before_persist' => false]);

        $this->user = User::factory()->create(['name' => 'Rita Reviewer']);
        $this->team = Team::factory()->create(['owner_id' => $this->user->id]);
        $this->user->update(['current_team_id' => $this->team->id]);
        $this->team->users()->attach($this->user, ['role' => 'owner']);
        $this->actingAs($this->user);

        $this->agent = Agent::factory()->for($this->team)->create(['name' => 'Writer Agent']);
        $this->crew = Crew::factory()->for($this->team)->create([
            'name' => 'Research Crew',
            'user_id' => $this->user->id,
            'coordinator_agent_id' => $this->agent->id,
            'qa_agent_id' => $this->agent->id,
        ]);
    }

    public function test_json_report_has_run_tasks_final_output_and_cost(): void
    {
        $run = $this->makeRun([
            'total_cost_credits' => 100,
            'max_credits_per_run' => 500,
            'final_output' => ['result' => 'The final answer'],
            'quality_score' => 0.9,
        ]);
        $this->makeTask($run, ['title' => 'Second task', 'sort_order' => 2, 'cost_credits' => 20]);
        $this->makeTask($run, [
            'title' => 'First task',
            'sort_order' => 1,
            'cost_credits' => 30,
            'attempt_number' => 2,
            'output' => ['result' => 'First output'],
            'qa_score' => 0.8,
            'qa_feedback' => [
                'feedback' => 'Looks right',
                'issues' => ['Missing a source'],
                'unverified' => ['The date claim'],
                'criterion_scores' => ['accuracy' => 0.7],
            ],
        ]);
        // A deleted agent keeps its name in the report.
        $this->agent->delete();

        $report = $this->downloadJson($run);

        $this->assertSame(1, $report['format_version']);
        $this->assertSame('Research Crew', $report['run']['crew_name']);
        $this->assertSame('Summarise the market', $report['run']['goal']);
        $this->assertSame('completed', $report['run']['status']);
        $this->assertTrue($report['run']['is_final']);
        $this->assertSame('sequential', $report['run']['process_type']);
        $this->assertSame(['First task', 'Second task'], array_column($report['tasks'], 'title'));

        $task = $report['tasks'][0];
        $this->assertSame('Writer Agent', $task['agent_name']);
        $this->assertFalse($task['external']);
        $this->assertSame(2, $task['attempt_number']);
        $this->assertSame(3, $task['max_attempts']);
        $this->assertSame('First output', $task['output']);
        $this->assertFalse($task['output_truncated']);
        $this->assertSame(0.8, $task['qa_score']);
        $this->assertSame('Looks right', $task['qa_feedback']);
        $this->assertSame(['Missing a source'], $task['issues']);
        $this->assertSame(['The date claim'], $task['unverified']);
        $this->assertSame(['accuracy' => 0.7], $task['criterion_scores']);

        $this->assertSame('The final answer', $report['final_output']['text']);
        $this->assertSame([
            'total_credits' => 100,
            'task_credits' => 50,
            'coordination_and_qa_credits' => 50,
            'max_credits_per_run' => 500,
        ], $report['cost']);
    }

    public function test_failed_run_reports_the_files_each_task_changed(): void
    {
        $run = $this->makeRun(['status' => CrewExecutionStatus::Failed]);
        $secret = 'ghp_'.str_repeat('a1', 20);
        $sha = str_repeat('abc1234', 5).'abcde';
        $this->makeTask($run, [
            'title' => 'Changed things',
            'status' => CrewTaskStatus::Failed,
            'sort_order' => 1,
            'workdir_changes' => [
                'changed_files' => [
                    ['path' => 'src/app.php', 'source' => 'commit'],
                    ['path' => "keys/{$secret}.txt", 'source' => 'worktree'],
                    ['path' => 'odd.txt', 'source' => 'something-else'],
                    ['source' => 'worktree'],
                    'not-an-entry',
                ],
                'new_commits' => [$sha, 'not-a-sha', 42],
                'changed_files_truncated' => true,
            ],
        ]);
        $this->makeTask($run, ['title' => 'Untouched', 'sort_order' => 2]);

        $report = $this->downloadJson($run);
        $changes = $report['tasks'][0]['workdir_changes'];

        $this->assertSame(['path' => 'src/app.php', 'source' => 'commit'], $changes['changed_files'][0]);
        $this->assertCount(2, $changes['changed_files']);
        $this->assertStringContainsString('[REDACTED]', $changes['changed_files'][1]['path']);
        $this->assertSame([$sha], $changes['new_commits']);
        $this->assertTrue($changes['truncated']);
        $this->assertNull($report['tasks'][1]['workdir_changes']);

        $markdown = (string) $this->download($run, 'md')->assertOk()->getContent();
        $this->assertStringContainsString('**Files changed**', $markdown);
        $this->assertStringContainsString('- src/app.php (commit)', $markdown);
        $this->assertStringContainsString('**New commits**', $markdown);
        $this->assertStringContainsString('- '.$sha, $markdown);
        $this->assertStringContainsString('(list truncated)', $markdown);
        $this->assertSame(1, substr_count($markdown, '**Files changed**'));

        foreach (['md', 'json'] as $format) {
            $this->assertStringNotContainsString($secret, (string) $this->download($run, $format)->getContent());
        }
    }

    public function test_long_output_is_cut_after_redaction(): void
    {
        $run = $this->makeRun();
        $secret = 'ghp_'.str_repeat('a1', 20);
        $this->makeTask($run, ['output' => ['result' => str_repeat('x', 99_990).' '.$secret.' tail']]);

        $task = $this->downloadJson($run)['tasks'][0];

        $this->assertTrue($task['output_truncated']);
        $this->assertStringContainsString('[truncated]', $task['output']);
        $this->assertStringNotContainsString('ghp_', $task['output']);
    }

    public function test_approvals_of_the_linked_experiment_are_listed(): void
    {
        $experiment = Experiment::factory()->create(['team_id' => $this->team->id, 'user_id' => $this->user->id]);
        $run = $this->makeRun(['experiment_id' => $experiment->id]);

        $approval = $this->makeApproval($experiment->id, $this->team->id, [
            'status' => ApprovalStatus::Approved,
            'reviewed_by' => $this->user->id,
            'reviewed_at' => now(),
            'context' => ['type' => 'first_review', 'private' => 'context-must-not-leak'],
            'callback_url' => 'https://example.test/callback-must-not-leak',
        ]);
        ApprovalVote::create([
            'approval_request_id' => $approval->id,
            'user_id' => $this->user->id,
            'decision' => 'approve',
            'notes' => 'Vote note',
        ]);
        $this->makeApproval($experiment->id, $this->team->id, [
            'status' => ApprovalStatus::Approved,
            'auto_approved_at' => now(),
            'context' => ['type' => 'auto_review'],
        ]);

        $other = Experiment::factory()->create(['team_id' => $this->team->id, 'user_id' => $this->user->id]);
        $this->makeApproval($other->id, $this->team->id, ['context' => ['type' => 'other_experiment']]);
        $this->makeApproval($experiment->id, Team::factory()->create()->id, ['context' => ['type' => 'other_team']]);

        $json = $this->download($run, 'json')->assertOk()->getContent();
        $report = json_decode((string) $json, true);

        $this->assertEqualsCanonicalizing(['first_review', 'auto_review'], array_column($report['approvals'], 'type'));
        $byType = array_column($report['approvals'], null, 'type');
        $first = $byType['first_review'];
        $this->assertSame('approved', $first['status']);
        $this->assertSame('Rita Reviewer', $first['reviewer_name']);
        $this->assertNotNull($first['reviewed_at']);
        $this->assertFalse($first['automatic']);
        $this->assertSame('Rita Reviewer', $first['votes'][0]['user_name']);
        $this->assertSame('approve', $first['votes'][0]['decision']);
        $this->assertNotNull($first['votes'][0]['created_at']);
        $this->assertTrue($byType['auto_review']['automatic']);
        $this->assertStringNotContainsString('must-not-leak', (string) $json);
        $this->assertStringNotContainsString($this->user->email, (string) $json);
        $this->assertStringContainsString('linked experiment', $report['notes'][0]);

        $markdown = (string) $this->download($run, 'md')->getContent();
        $this->assertStringContainsString('automatic', $markdown);
        $this->assertStringContainsString('Rita Reviewer', $markdown);
    }

    public function test_run_without_an_experiment_has_no_approvals_and_says_why(): void
    {
        $report = $this->downloadJson($this->makeRun());

        $this->assertSame([], $report['approvals']);
        $this->assertStringContainsString('no approvals can be linked', $report['notes'][0]);
    }

    public function test_secrets_are_redacted_in_both_formats(): void
    {
        $secrets = [];
        foreach (['goal', 'title', 'description', 'output', 'feedback', 'error', 'final', 'notes'] as $place) {
            $secrets[$place] = 'ghp_'.str_pad($place, 40, 'Z9');
        }
        // Recognised only by its JSON field name, so only in encoded text.
        $secrets['field'] = 'abcd1234'.'efgh5678';
        $secrets['final_field'] = 'wxyz9876'.'stuv5432';

        $experiment = Experiment::factory()->create(['team_id' => $this->team->id, 'user_id' => $this->user->id]);
        $run = $this->makeRun([
            'experiment_id' => $experiment->id,
            'goal' => 'Use '.$secrets['goal'],
            'error_message' => 'Failed with '.$secrets['error'],
            'final_output' => ['api_key' => $secrets['final_field'], 'note' => $secrets['final']],
        ]);
        $this->makeTask($run, [
            'title' => 'Title '.$secrets['title'],
            'description' => 'Description '.$secrets['description'],
            'output' => ['api_key' => $secrets['field'], 'note' => $secrets['output']],
            'qa_feedback' => ['feedback' => 'Saw '.$secrets['feedback'], 'issues' => [['password' => $secrets['field']]]],
        ]);
        $this->makeApproval($experiment->id, $this->team->id, ['reviewer_notes' => 'Note '.$secrets['notes']]);

        foreach (['md', 'json'] as $format) {
            $body = (string) $this->download($run, $format)->assertOk()->getContent();

            foreach ($secrets as $place => $secret) {
                $this->assertStringNotContainsString($secret, $body, "{$place} leaked in {$format}");
            }
            $this->assertStringContainsString('[REDACTED]', $body);
        }
    }

    public function test_secrets_inside_structured_values_are_redacted(): void
    {
        $env = 'envpass'.'1234';
        $json = 'jsonpass'.'5678';
        $field = 'fieldpass'.'9012';
        // Neither value is recognisable any more once the array is encoded.
        $nested = [
            'steps' => [['out' => "DB_HOST=db\nDB_PASSWORD={$env}\nDB_PORT=5432"]],
            'data' => (string) json_encode(['password' => $json]),
            'api_key' => $field,
        ];

        $run = $this->makeRun(['final_output' => ['result' => $nested]]);
        $this->makeTask($run, [
            'output' => $nested,
            'qa_feedback' => [
                'feedback' => $nested,
                'issues' => [$nested],
                'unverified' => $nested,
                'criterion_scores' => $nested,
            ],
        ]);

        foreach (['md', 'json'] as $format) {
            $body = (string) $this->download($run, $format)->assertOk()->getContent();

            foreach ([$env, $json, $field] as $secret) {
                $this->assertStringNotContainsString($secret, $body);
            }
            $this->assertStringContainsString('DB_PASSWORD=[REDACTED]', $body);
        }

        $report = $this->downloadJson($run);
        $this->assertStringContainsString('DB_PASSWORD=[REDACTED]', $report['tasks'][0]['output']);
        $this->assertStringContainsString('DB_PASSWORD=[REDACTED]', $report['final_output']['text']);
        $this->assertStringContainsString('DB_PORT=5432', $report['final_output']['text']);
    }

    public function test_a_secret_in_the_crew_name_is_not_in_the_file_name(): void
    {
        $secret = 'ghp_'.str_repeat('a1', 20);
        $this->crew->update(['name' => 'Crew '.$secret]);

        $response = $this->download($this->makeRun(), 'md')->assertOk();

        $this->assertStringNotContainsString(str_repeat('a1', 20), (string) $response->headers->get('Content-Disposition'));
        $this->assertStringNotContainsString($secret, (string) $response->getContent());
    }

    public function test_access_is_limited_to_the_runs_team(): void
    {
        $run = $this->makeRun();

        $otherTeam = Team::factory()->create();
        $otherCrew = Crew::factory()->for($otherTeam)->create([
            'user_id' => $this->user->id,
            'coordinator_agent_id' => $this->agent->id,
            'qa_agent_id' => $this->agent->id,
        ]);
        $foreign = $this->makeRun(['team_id' => $otherTeam->id, 'crew_id' => $otherCrew->id]);

        $this->download($foreign, 'md')->assertNotFound();
        $this->download($foreign, 'json')->assertNotFound();
        $this->get('/crew-executions/not-a-uuid/report')->assertNotFound();
        $this->get('/crew-executions/'.Str::uuid().'/report')->assertNotFound();
        $this->getJson(route('crews.report', ['execution' => $run->id, 'format' => 'pdf']))->assertStatus(422);

        $viewer = User::factory()->create(['current_team_id' => $this->team->id]);
        $this->team->users()->attach($viewer, ['role' => 'viewer']);
        $this->actingAs($viewer);
        $this->download($run, 'md')->assertOk();

        auth()->logout();
        $this->download($run, 'md')->assertRedirect(route('login'));
    }

    public function test_response_is_a_private_attachment_with_a_safe_name(): void
    {
        $run = $this->makeRun();
        $short = substr((string) $run->id, 0, 8);
        $this->crew->update(['name' => 'Екип "A/B"']);

        $markdown = $this->get(route('crews.report', ['execution' => $run->id]))->assertOk();
        $this->assertStringStartsWith('text/markdown', (string) $markdown->headers->get('Content-Type'));
        $disposition = (string) $markdown->headers->get('Content-Disposition');
        $this->assertMatchesRegularExpression('/^attachment; filename="[a-z0-9\-]+-'.$short.'\.md"$/', $disposition);

        $json = $this->download($run, 'json')->assertOk();
        $this->assertStringStartsWith('application/json', (string) $json->headers->get('Content-Type'));
        $this->assertStringContainsString($short.'.json"', (string) $json->headers->get('Content-Disposition'));

        foreach ([$markdown, $json] as $response) {
            $cache = (string) $response->headers->get('Cache-Control');
            $this->assertStringContainsString('no-store', $cache);
            $this->assertStringContainsString('private', $cache);
        }

        $this->crew->update(['name' => '"/\\"']);
        $this->assertSame(
            'attachment; filename="crew-'.$short.'.md"',
            $this->download($run, 'md')->headers->get('Content-Disposition'),
        );
    }

    private function download(CrewExecution $run, string $format): TestResponse
    {
        return $this->get(route('crews.report', ['execution' => $run->id, 'format' => $format]));
    }

    /**
     * @return array<string, mixed>
     */
    private function downloadJson(CrewExecution $run): array
    {
        return json_decode((string) $this->download($run, 'json')->assertOk()->getContent(), true);
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function makeRun(array $attributes = []): CrewExecution
    {
        $run = new CrewExecution;
        $run->forceFill(array_merge([
            'team_id' => $this->team->id,
            'crew_id' => $this->crew->id,
            'goal' => 'Summarise the market',
            'status' => CrewExecutionStatus::Completed,
            'config_snapshot' => ['process_type' => CrewProcessType::Sequential->value],
        ], $attributes));
        $run->save();

        return $run;
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function makeTask(CrewExecution $run, array $attributes = []): CrewTaskExecution
    {
        $task = new CrewTaskExecution;
        $task->forceFill(array_merge([
            'crew_execution_id' => $run->id,
            'agent_id' => $this->agent->id,
            'title' => 'A task',
            'description' => 'Do the work',
            'status' => CrewTaskStatus::Validated,
            'input_context' => [],
            'depends_on' => [],
            'attempt_number' => 1,
            'max_attempts' => 3,
            'sort_order' => 0,
        ], $attributes));
        $task->save();

        return $task;
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function makeApproval(string $experimentId, string $teamId, array $attributes = []): ApprovalRequest
    {
        return ApprovalRequest::factory()->create(array_merge([
            'team_id' => $teamId,
            'experiment_id' => $experimentId,
            'outbound_proposal_id' => null,
        ], $attributes));
    }
}

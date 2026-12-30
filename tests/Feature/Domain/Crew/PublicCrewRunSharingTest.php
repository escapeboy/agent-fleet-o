<?php

declare(strict_types=1);

namespace Tests\Feature\Domain\Crew;

use App\Domain\Agent\Models\Agent;
use App\Domain\Approval\Enums\ApprovalStatus;
use App\Domain\Approval\Models\ApprovalRequest;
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

class PublicCrewRunSharingTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private Team $team;

    private Agent $agent;

    private Crew $crew;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
        config(['ai_safety.redact_before_persist' => false]);

        $this->user = User::factory()->create(['name' => 'Rita Reviewer']);
        $this->team = Team::factory()->create(['owner_id' => $this->user->id]);
        $this->user->update(['current_team_id' => $this->team->id]);
        $this->team->users()->attach($this->user, ['role' => 'owner']);

        $this->agent = Agent::factory()->for($this->team)->create(['name' => 'Writer Agent']);
        $this->crew = Crew::factory()->for($this->team)->create([
            'name' => 'Research Crew',
            'user_id' => $this->user->id,
            'coordinator_agent_id' => $this->agent->id,
            'qa_agent_id' => $this->agent->id,
        ]);
    }

    public function test_a_guest_sees_the_report_of_a_shared_run(): void
    {
        $run = $this->makeRun(['final_output' => ['result' => 'The final answer']]);
        $this->makeTask($run, [
            'title' => 'Draft the summary',
            'output' => ['result' => 'First output'],
            'qa_score' => 0.83,
        ]);

        $this->open($run)->assertOk()
            ->assertSee('Research Crew')
            ->assertSee('Summarise the market')
            ->assertSee('Draft the summary')
            ->assertSee('Writer Agent')
            ->assertSee('First output')
            ->assertSee('83%')
            ->assertSee('The final answer')
            ->assertDontSee('not finished');
    }

    public function test_a_reopened_run_says_it_is_not_finished(): void
    {
        $run = $this->makeRun(['status' => CrewExecutionStatus::Executing]);

        $this->open($run)->assertOk()->assertSee('not finished');
    }

    public function test_bad_revoked_and_expired_links_are_not_found(): void
    {
        $run = $this->makeRun();
        $token = $this->share($run);

        $this->get('/share/crew-run/'.bin2hex(random_bytes(32)))->assertNotFound();
        $this->get('/share/crew-run/not-a-token')->assertNotFound();
        $this->get('/share/crew-run/'.$token.'x')->assertNotFound();

        $run->forceFill(['share_expires_at' => now()->subMinute()])->save();
        $this->get('/share/crew-run/'.$token)->assertNotFound();

        $run->forceFill(['share_expires_at' => null])->save();
        $this->get('/share/crew-run/'.$token)->assertNotFound();

        $run->forceFill(['share_token' => null, 'share_expires_at' => now()->addDay()])->save();
        $this->get('/share/crew-run/'.$token)->assertNotFound();

        $run->forceFill(['share_token' => $token])->save();
        $this->get('/share/crew-run/'.$token)->assertOk();

        $this->crew->delete();
        $this->get('/share/crew-run/'.$token)->assertNotFound();
    }

    public function test_costs_are_hidden_by_default(): void
    {
        $run = $this->makeRun([
            'status' => CrewExecutionStatus::Failed,
            'total_cost_credits' => 987654,
            'max_credits_per_run' => 765432,
            'error_message' => 'Crew run budget exceeded: spent 987654 of 765432 credits.',
        ]);
        $this->makeTask($run, ['cost_credits' => 43219]);

        $response = $this->open($run)->assertOk();

        foreach (['987654', '987,654', '43219', '43,219', '765432', '765,432', 'credits', 'Credits'] as $hidden) {
            $response->assertDontSee($hidden);
        }

        $run->forceFill(['share_config' => ['show_costs' => true]])->save();

        $this->get('/share/crew-run/'.$run->getAttribute('share_token'))->assertOk()
            ->assertSee('987,654')
            ->assertSee('43,219')
            ->assertSee('credits')
            ->assertDontSee('765,432')
            ->assertDontSee('765432');
    }

    public function test_private_details_never_appear(): void
    {
        $experiment = Experiment::factory()->create(['team_id' => $this->team->id, 'user_id' => $this->user->id]);
        $secret = 'ghp_'.str_repeat('a1', 20);
        $run = $this->makeRun([
            'experiment_id' => $experiment->id,
            'error_message' => 'run-error-must-not-leak',
        ]);
        $task = $this->makeTask($run, [
            'description' => 'description-must-not-leak',
            'error_message' => 'task-error-must-not-leak',
            'output' => ['result' => "Visible text {$secret}\n\n<script>alert('x')</script>\n\n<img src=x onerror=alert(1)>\n\n[bad](javascript:alert(2))"],
        ]);
        ApprovalRequest::factory()->create([
            'team_id' => $this->team->id,
            'experiment_id' => $experiment->id,
            'outbound_proposal_id' => null,
            'status' => ApprovalStatus::Approved,
            'reviewed_by' => $this->user->id,
            'reviewed_at' => now(),
            'reviewer_notes' => 'notes-must-not-leak',
        ]);

        $response = $this->open($run)->assertOk()->assertSee('Visible text');

        foreach ([
            'must-not-leak', 'Rita Reviewer', $secret, "<script>alert('x')", 'onerror', 'href="javascript:',
            $run->id, $this->crew->id, $this->team->id, $this->agent->id, $task->id, $experiment->id,
        ] as $hidden) {
            $response->assertDontSee((string) $hidden, false);
        }
    }

    public function test_changed_files_and_commits_stay_private(): void
    {
        $run = $this->makeRun();
        $sha = str_repeat('abcde12345', 4);
        $task = $this->makeTask($run, [
            'title' => 'Shared task',
            'workdir_changes' => [
                'changed_files' => [['path' => 'private/path-must-not-leak.php', 'source' => 'commit']],
                'new_commits' => [$sha],
            ],
        ]);
        $this->assertNotNull($task->fresh()?->getAttribute('workdir_changes'));

        $this->open($run)->assertOk()
            ->assertSee('Shared task')
            ->assertDontSee('must-not-leak')
            ->assertDontSee(substr($sha, 0, 7));
    }

    public function test_ids_inside_structured_outputs_are_masked(): void
    {
        $reviewer = Agent::factory()->for($this->team)->create();
        $run = $this->makeRun();
        $task = $this->makeTask($run, [
            'output' => ['sections' => ['Task part'], 'agent_id' => $this->agent->id],
            'qa_feedback' => [
                'feedback' => "Checked by {$reviewer->id}",
                'issues' => ["See task {$run->id}"],
                'criterion_scores' => ["criterion {$reviewer->id}" => 0.7],
            ],
        ]);
        // No readable text key, so the whole JSON is published.
        $run->forceFill(['final_output' => [
            'sections' => ['Final part'],
            'output_review' => ['score' => 0.4, 'reviewer_agent_id' => $reviewer->id],
            '_arbitration' => ['winner' => ['task_id' => $task->id, 'agent_id' => strtoupper((string) $this->agent->id)]],
        ]])->save();

        $response = $this->open($run)->assertOk()
            ->assertSee('Task part')
            ->assertSee('Final part')
            ->assertSee('[ID removed]');

        foreach ([$reviewer->id, $this->agent->id, strtoupper((string) $this->agent->id), $task->id, $run->id] as $id) {
            $response->assertDontSee((string) $id, false);
        }
    }

    public function test_long_output_is_not_cut_again(): void
    {
        $run = $this->makeRun();
        $this->makeTask($run, ['output' => ['result' => str_repeat('word ', 3000).'the-very-end']]);

        $this->open($run)->assertOk()->assertSee('the-very-end');
    }

    public function test_a_user_of_another_team_sees_the_same_names(): void
    {
        $run = $this->makeRun();
        $this->makeTask($run);

        $other = User::factory()->create();
        $otherTeam = Team::factory()->create(['owner_id' => $other->id]);
        $other->update(['current_team_id' => $otherTeam->id]);
        $otherTeam->users()->attach($other, ['role' => 'owner']);
        $this->actingAs($other);

        $this->open($run)->assertOk()
            ->assertSee('Research Crew')
            ->assertSee('Writer Agent');
        $this->get(route('crews.report', ['execution' => $run->id]))->assertNotFound();
    }

    public function test_the_page_is_not_indexed_or_cached(): void
    {
        $response = $this->open($this->makeRun())->assertOk()
            ->assertHeader('X-Robots-Tag', 'noindex, nofollow')
            ->assertSee('<meta name="robots" content="noindex, nofollow">', false)
            ->assertSee('<meta name="referrer" content="no-referrer">', false);

        $cache = (string) $response->headers->get('Cache-Control');
        $this->assertStringContainsString('no-store', $cache);
        $this->assertStringContainsString('private', $cache);

        $this->get('/share/crew-run/'.bin2hex(random_bytes(32)))
            ->assertNotFound()
            ->assertHeader('X-Robots-Tag', 'noindex, nofollow');
    }

    private function open(CrewExecution $run): TestResponse
    {
        return $this->get('/share/crew-run/'.$this->share($run));
    }

    private function share(CrewExecution $run): string
    {
        $token = Str::lower(bin2hex(random_bytes(32)));
        $run->forceFill([
            'share_token' => $token,
            'share_expires_at' => now()->addWeek(),
            'share_config' => ['show_costs' => false],
        ])->save();

        return $token;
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
}

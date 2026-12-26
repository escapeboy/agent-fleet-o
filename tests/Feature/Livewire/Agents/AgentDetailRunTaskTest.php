<?php

namespace Tests\Feature\Livewire\Agents;

use App\Domain\Agent\Actions\ExecuteAgentAction;
use App\Domain\Agent\Enums\AgentStatus;
use App\Domain\Agent\Jobs\RunAgentTaskJob;
use App\Domain\Agent\Models\Agent;
use App\Domain\Agent\Models\AgentExecution;
use App\Domain\Budget\Services\MemberSpendLimit;
use App\Domain\Shared\Models\Team;
use App\Livewire\Agents\AgentDetailPage;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Testing\Fakes\QueueFake;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Tests\TestCase;

class AgentDetailRunTaskTest extends TestCase
{
    use RefreshDatabase;

    private const IN_PROGRESS = 'A run you started for this agent is already in progress.';

    private User $user;

    private Team $team;

    private Agent $agent;

    private QueueFake $queue;

    protected function setUp(): void
    {
        parent::setUp();

        Cache::flush();
        $this->queue = Queue::fake();

        $this->user = User::factory()->create();
        $this->team = $this->makeTeam($this->user);
        $this->team->users()->attach($this->user->id, ['role' => 'owner']);
        $this->user->update(['current_team_id' => $this->team->id]);
        $this->actingAs($this->user);

        $this->agent = Agent::factory()->create([
            'team_id' => $this->team->id,
            'provider' => 'anthropic',
            'model' => 'claude-sonnet-4-5',
        ]);
    }

    private function makeTeam(User $owner): Team
    {
        return Team::create([
            'name' => 'Run Task Team',
            'slug' => 'run-task-'.uniqid(),
            'owner_id' => $owner->id,
            'settings' => [],
        ]);
    }

    private function page(): Testable
    {
        return Livewire::test(AgentDetailPage::class, ['agent' => $this->agent]);
    }

    private function submit(string $task = 'Summarise the news'): Testable
    {
        return $this->page()->set('runTaskInput', $task)->call('runTask');
    }

    private function pushedJob(): RunAgentTaskJob
    {
        $job = $this->queue->pushed(RunAgentTaskJob::class)->first();
        $this->assertInstanceOf(RunAgentTaskJob::class, $job);

        return $job;
    }

    /**
     * @param  array<model-property<AgentExecution>, mixed>  $attributes
     */
    private function execution(Agent $agent, array $attributes): AgentExecution
    {
        return AgentExecution::create(array_merge([
            'agent_id' => $agent->id,
            'team_id' => $agent->team_id,
            'status' => 'completed',
            'duration_ms' => 10,
            'cost_credits' => 0,
        ], $attributes));
    }

    private function finishRun(AgentExecution $execution): void
    {
        Cache::put(RunAgentTaskJob::resultKey($this->pushedJob()->runId), ['execution_id' => $execution->id], 3600);
    }

    public function test_run_task_queues_one_job_with_task_agent_team_and_user(): void
    {
        $this->submit('  Summarise the news  ')
            ->assertHasNoErrors()
            ->assertSet('runTaskInput', '');

        Queue::assertPushed(RunAgentTaskJob::class, 1);
        $job = $this->pushedJob();
        $this->assertSame('Summarise the news', $job->task);
        $this->assertSame($this->agent->id, $job->agentId);
        $this->assertSame($this->team->id, $job->teamId);
        $this->assertSame($this->user->id, $job->userId);
    }

    public function test_invalid_task_gives_validation_error_and_queues_nothing(): void
    {
        foreach (['', "   \n  ", str_repeat('a', 10001)] as $task) {
            $this->submit($task)->assertHasErrors('runTaskInput');
        }

        Queue::assertNotPushed(RunAgentTaskJob::class);
    }

    public function test_viewer_sees_no_task_box_and_cannot_run(): void
    {
        $this->page()->assertSeeHtml('id="run-agent"');

        $viewer = User::factory()->create();
        $this->team->users()->attach($viewer->id, ['role' => 'viewer']);
        $viewer->update(['current_team_id' => $this->team->id]);
        $this->actingAs($viewer);

        $this->page()->assertDontSeeHtml('id="run-agent"');
        $this->submit()->assertForbidden();

        Queue::assertNotPushed(RunAgentTaskJob::class);
    }

    public function test_agent_of_another_team_than_the_current_one_is_forbidden(): void
    {
        $other = $this->makeTeam($this->user);
        $other->users()->attach($this->user->id, ['role' => 'owner']);
        $this->agent = Agent::factory()->create(['team_id' => $other->id]);

        $this->submit()->assertForbidden();

        Queue::assertNotPushed(RunAgentTaskJob::class);
    }

    public function test_disabled_agent_is_refused(): void
    {
        $this->agent->update(['status' => AgentStatus::Disabled]);

        $this->submit()
            ->assertHasErrors('runTaskInput')
            ->assertSee(ExecuteAgentAction::DISABLED_ERROR);

        Queue::assertNotPushed(RunAgentTaskJob::class);
    }

    public function test_exhausted_agent_budget_is_refused(): void
    {
        $this->agent->update([
            'budget_cap_credits' => 10,
            'budget_spent_credits' => 10,
            'budget_period' => null,
        ]);

        $this->submit()
            ->assertHasErrors('runTaskInput')
            ->assertSee('Agent budget cap reached');

        Queue::assertNotPushed(RunAgentTaskJob::class);
    }

    public function test_reached_member_spend_cap_is_refused(): void
    {
        DB::table('team_user')
            ->where('team_id', $this->team->id)
            ->where('user_id', $this->user->id)
            ->update(['monthly_budget_cap_credits' => 100]);
        $this->execution($this->agent, ['cost_credits' => 100, 'triggered_by_user_id' => $this->user->id]);

        $this->submit()
            ->assertHasErrors('runTaskInput')
            ->assertSee(MemberSpendLimit::ERROR_PREFIX);

        Queue::assertNotPushed(RunAgentTaskJob::class);
    }

    public function test_halted_team_is_refused(): void
    {
        $this->team->update(['agents_halted_at' => now()]);

        $this->submit()
            ->assertHasErrors('runTaskInput')
            ->assertSee(RunAgentTaskJob::HALTED_MESSAGE);

        Queue::assertNotPushed(RunAgentTaskJob::class);
    }

    public function test_second_run_while_pending_is_not_queued(): void
    {
        $component = $this->submit();

        $component->set('runTaskInput', 'Again')->call('runTask')->assertSee(self::IN_PROGRESS);
        $this->submit('From a new page')->assertSee(self::IN_PROGRESS);

        Queue::assertPushed(RunAgentTaskJob::class, 1);
    }

    public function test_page_shows_pending_then_completed_output(): void
    {
        $component = $this->submit()
            ->assertSeeHtml('wire:poll.5s')
            ->assertSee('Running your task');

        $this->finishRun($this->execution($this->agent, ['output' => ['result' => 'The <b>answer</b>']]));

        $component->call('$refresh')
            ->assertSee('The <b>answer</b>')
            ->assertDontSeeHtml('wire:poll.5s');
    }

    public function test_page_shows_error_of_failed_run(): void
    {
        $component = $this->submit();
        $this->finishRun($this->execution($this->agent, ['status' => 'failed', 'error_message' => 'Model exploded']));

        $component->call('$refresh')
            ->assertSee('Model exploded')
            ->assertDontSeeHtml('wire:poll.5s');
    }

    public function test_run_without_output_says_so(): void
    {
        $component = $this->submit();
        $this->finishRun($this->execution($this->agent, ['output' => null]));

        $component->call('$refresh')
            ->assertSee('Result')
            ->assertSee('The run returned no details.');
    }

    public function test_degraded_run_is_shown_as_failed(): void
    {
        $component = $this->submit();
        $this->finishRun($this->execution($this->agent, [
            'output' => ['result' => 'Canned recovery notice'],
            'quality_details' => ['degraded' => 'tool_recovery_exhausted'],
        ]));

        $component->call('$refresh')
            ->assertSee('Run failed')
            ->assertSee('Canned recovery notice');
    }

    public function test_shown_result_survives_expiry_of_the_cached_copy(): void
    {
        $component = $this->submit();
        $this->finishRun($this->execution($this->agent, ['output' => ['result' => 'The answer']]));
        $component->call('$refresh')->assertSee('The answer');

        Cache::flush();
        $this->travel(61)->minutes();

        $component->call('$refresh')
            ->assertSee('The answer')
            ->assertDontSee('No result yet');
    }

    public function test_reloaded_page_picks_up_the_users_own_latest_run(): void
    {
        $this->submit();

        $this->page()->assertSee('Running your task');

        $this->finishRun($this->execution($this->agent, ['output' => ['result' => 'The answer']]));
        $this->page()->assertSee('The answer');

        $member = User::factory()->create();
        $this->team->users()->attach($member->id, ['role' => 'member']);
        $member->update(['current_team_id' => $this->team->id]);
        $this->actingAs($member);

        $this->page()->assertDontSee('The answer');
    }

    public function test_page_shows_clarification_question(): void
    {
        $component = $this->submit();
        $this->finishRun($this->execution($this->agent, [
            'status' => 'awaiting_clarification',
            'output' => ['awaiting_clarification' => true, 'question' => 'Which week do you mean?'],
        ]));

        $component->call('$refresh')
            ->assertSee('Which week do you mean?')
            ->assertDontSeeHtml('wire:poll.5s');
    }

    public function test_execution_of_another_agent_is_never_shown(): void
    {
        $component = $this->submit();
        $other = Agent::factory()->create(['team_id' => $this->team->id]);
        $this->finishRun($this->execution($other, ['output' => ['result' => 'Someone elses secret']]));

        $component->call('$refresh')
            ->assertDontSee('Someone elses secret')
            ->assertDontSeeHtml('wire:poll.5s');
    }

    public function test_page_stops_polling_after_fifteen_minutes(): void
    {
        $component = $this->submit();

        $this->travel(16)->minutes();

        $component->call('$refresh')
            ->assertSee('Check the Executions tab')
            ->assertDontSeeHtml('wire:poll.5s');
    }
}

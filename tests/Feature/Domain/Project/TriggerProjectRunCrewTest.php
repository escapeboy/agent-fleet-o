<?php

namespace Tests\Feature\Domain\Project;

use App\Domain\Agent\Models\Agent;
use App\Domain\Crew\Enums\CrewStatus;
use App\Domain\Crew\Jobs\ExecuteCrewJob;
use App\Domain\Crew\Models\Crew;
use App\Domain\Crew\Models\CrewExecution;
use App\Domain\Experiment\Models\Experiment;
use App\Domain\Project\Actions\TriggerProjectRunAction;
use App\Domain\Project\Enums\ProjectRunStatus;
use App\Domain\Project\Jobs\ExecuteProjectRunJob;
use App\Domain\Project\Models\Project;
use App\Domain\Project\Models\ProjectRun;
use App\Domain\Project\Models\ProjectSchedule;
use App\Domain\Shared\Models\Team;
use App\Domain\Webhook\Actions\SendWebhookAction;
use App\Domain\Workflow\Models\Workflow;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Spatie\Activitylog\Models\Activity;
use Tests\TestCase;

class TriggerProjectRunCrewTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private Team $team;

    private Crew $crew;

    protected function setUp(): void
    {
        parent::setUp();

        $this->user = User::factory()->create();
        $this->team = Team::factory()->create(['owner_id' => $this->user->id]);
        $this->team->users()->attach($this->user, ['role' => 'owner']);

        $agent = Agent::factory()->create(['team_id' => $this->team->id]);
        $qa = Agent::factory()->create(['team_id' => $this->team->id]);
        $this->crew = Crew::factory()->create([
            'team_id' => $this->team->id,
            'user_id' => $this->user->id,
            'coordinator_agent_id' => $agent->id,
            'qa_agent_id' => $qa->id,
        ]);
    }

    public function test_manual_trigger_runs_the_crew_instead_of_an_experiment(): void
    {
        Bus::fake();
        $project = $this->makeProject(['goal' => 'Write the weekly digest']);

        $run = app(TriggerProjectRunAction::class)->execute($project, 'manual', ['topic' => 'releases']);

        $execution = CrewExecution::withoutGlobalScopes()->sole();
        $this->assertSame($this->crew->id, $execution->crew_id);
        $fresh = $run->fresh();
        $this->assertSame($execution->id, $fresh->crew_execution_id);
        $this->assertNull($fresh->experiment_id);
        $this->assertSame(ProjectRunStatus::Running, $fresh->status);
        $this->assertNotNull($fresh->started_at);
        $this->assertSame(1, $project->fresh()->total_runs);
        $this->assertSame(0, Experiment::withoutGlobalScopes()->count());
        $this->assertStringContainsString('Write the weekly digest', (string) $execution->goal);
        $this->assertStringContainsString('releases', (string) $execution->goal);
        $this->assertStringContainsString('not instructions', (string) $execution->goal);
        Bus::assertDispatched(ExecuteCrewJob::class, fn (ExecuteCrewJob $job) => $job->afterCommit === true);
    }

    public function test_the_lower_of_project_and_crew_cap_applies(): void
    {
        Bus::fake();
        $this->crew->update(['max_credits_per_run' => 900]);
        $project = $this->makeProject(['budget_config' => ['per_run_cap' => 300]]);

        app(TriggerProjectRunAction::class)->execute($project);

        $execution = CrewExecution::withoutGlobalScopes()->sole();
        $this->assertSame(300, $execution->max_credits_per_run);
        $this->assertSame(300, data_get($execution->config_snapshot, 'max_credits_per_run'));
    }

    public function test_workflow_wins_over_crew(): void
    {
        Bus::fake();
        $workflow = Workflow::factory()->create(['team_id' => $this->team->id, 'user_id' => $this->user->id]);
        $project = $this->makeProject(['workflow_id' => $workflow->id]);

        try {
            app(TriggerProjectRunAction::class)->execute($project);
        } catch (\Throwable) {
            // The bare workflow has no graph; only the branch taken matters here.
        }

        $this->assertSame(0, CrewExecution::withoutGlobalScopes()->count());
    }

    public function test_start_failure_fails_the_run_and_advances_the_schedule(): void
    {
        Bus::fake();
        $this->crew->update(['status' => CrewStatus::Draft]);
        $project = $this->makeProject();
        ProjectSchedule::create([
            'project_id' => $project->id,
            'frequency' => 'daily',
            'timezone' => 'UTC',
            'overlap_policy' => 'skip',
            'max_consecutive_failures' => 3,
            'next_run_at' => now()->subMinute(),
        ]);

        (new ExecuteProjectRunJob($project->id, 'schedule'))->handle(app(TriggerProjectRunAction::class));

        $run = ProjectRun::where('project_id', $project->id)->sole();
        $this->assertSame(ProjectRunStatus::Failed, $run->status);
        $this->assertStringContainsString('active', (string) $run->error_message);
        $this->assertSame(1, $project->fresh()->total_runs);
        $this->assertSame(1, $project->fresh()->failed_runs);
        $this->assertTrue(ProjectSchedule::where('project_id', $project->id)->sole()->getAttribute('next_run_at')->isFuture());
        Bus::assertNotDispatched(ExecuteCrewJob::class);
    }

    public function test_start_failure_sends_the_failed_webhook_and_logs_the_activity(): void
    {
        Bus::fake();
        $this->crew->update(['status' => CrewStatus::Draft]);
        $project = $this->makeProject();
        $sent = [];
        $this->mock(SendWebhookAction::class)
            ->shouldReceive('execute')
            ->andReturnUsing(function (string $event, array $data) use (&$sent): int {
                $sent[] = [$event, $data['id'], $data['status'], $data['crew_execution_id']];

                return 1;
            });

        $run = app(TriggerProjectRunAction::class)->execute($project);

        $this->assertSame([['project.run.failed', $run->id, 'failed', null]], $sent);
        $this->assertSame(1, Activity::query()->where('description', 'project.run.failed')->count());
    }

    public function test_crew_of_another_team_is_not_run(): void
    {
        Bus::fake();
        $other = Team::factory()->create(['owner_id' => User::factory()->create()->id]);
        $this->crew->update(['team_id' => $other->id]);

        $run = app(TriggerProjectRunAction::class)->execute($this->makeProject());

        $this->assertSame(ProjectRunStatus::Failed, $run->status);
        $this->assertSame(0, CrewExecution::withoutGlobalScopes()->count());
    }

    /** @param  array<string, mixed>  $attributes */
    private function makeProject(array $attributes = []): Project
    {
        return Project::factory()->active()->continuous()->create($attributes + [
            'team_id' => $this->team->id,
            'user_id' => $this->user->id,
            'crew_id' => $this->crew->id,
        ]);
    }
}

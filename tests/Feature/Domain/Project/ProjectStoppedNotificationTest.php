<?php

namespace Tests\Feature\Domain\Project;

use App\Domain\Credential\Services\SecretPatternLibrary;
use App\Domain\Credential\Services\SecretRedactor;
use App\Domain\Project\Actions\FinalizeProjectRunAction;
use App\Domain\Project\Actions\StopProjectAfterFailuresAction;
use App\Domain\Project\Enums\ProjectRunStatus;
use App\Domain\Project\Enums\ProjectStatus;
use App\Domain\Project\Jobs\ExecuteProjectRunJob;
use App\Domain\Project\Models\Project;
use App\Domain\Project\Models\ProjectRun;
use App\Domain\Project\Models\ProjectSchedule;
use App\Domain\Project\Services\ProjectScheduler;
use App\Domain\Shared\Jobs\SendPushNotificationJob;
use App\Domain\Shared\Models\Team;
use App\Domain\Shared\Models\UserNotification;
use App\Domain\Shared\Notifications\AlertEmailNotification;
use App\Domain\Shared\Services\NotificationService;
use App\Models\User;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Mockery\MockInterface;
use RuntimeException;
use Tests\TestCase;

class ProjectStoppedNotificationTest extends TestCase
{
    use RefreshDatabase;

    private const TYPE = 'project.schedule.stopped';

    private User $owner;

    private User $creator;

    private Team $team;

    protected function setUp(): void
    {
        parent::setUp();

        Queue::fake();
        Notification::fake();

        $this->owner = User::factory()->create();
        $this->creator = User::factory()->create();
        $this->team = Team::factory()->create(['owner_id' => $this->owner->id]);
        $this->team->users()->attach($this->owner->id, ['role' => 'owner']);
        $this->team->users()->attach($this->creator->id, ['role' => 'member']);
    }

    public function test_the_failure_that_reaches_the_limit_stops_the_project_and_notifies_the_owner(): void
    {
        $project = $this->makeProject();
        $this->addFailedRuns($project, 2);

        $this->failNewRun($project, 3, 'Disk is full');

        $this->assertSame(ProjectStatus::Failed, $this->storedStatus($project));
        $row = $this->notices()->sole();
        $this->assertSame($this->creator->id, $row->user_id);
        $this->assertSame($this->team->id, $row->team_id);
        $this->assertSame('Project Stopped After Repeated Failures', $row->title);
        $this->assertSame(
            'Project "Nightly report" was stopped after 3 consecutive failed runs. Its schedule will not run again until you restart it. Last error: Disk is full',
            $row->body,
        );
        $this->assertSame("/projects/{$project->id}", $row->action_url);
        $this->assertSame($project->id, data_get($row->data, 'project_id'));
        $this->assertSame(3, data_get($row->data, 'consecutive_failures'));
        $this->assertSame("/projects/{$project->id}", data_get($row->data, 'url'));
        Notification::assertSentToTimes($this->creator, AlertEmailNotification::class, 1);
        Queue::assertPushed(SendPushNotificationJob::class, 1);
    }

    public function test_the_scheduler_stops_a_project_at_the_limit_and_notifies_once(): void
    {
        $project = $this->makeProject();
        $this->addFailedRuns($project, 3);

        app(ProjectScheduler::class)->evaluateDueProjects();

        $this->assertSame(ProjectStatus::Failed, $this->storedStatus($project));
        Queue::assertNotPushed(ExecuteProjectRunJob::class);
        $row = $this->notices()->sole();
        $this->assertSame($this->creator->id, $row->user_id);
        $this->assertStringContainsString('3 consecutive failed runs', $row->body);
        Notification::assertSentToTimes($this->creator, AlertEmailNotification::class, 1);
    }

    public function test_the_notice_goes_out_only_once(): void
    {
        $project = $this->makeProject();
        $stale = $this->reload($project);
        $this->addFailedRuns($project, 2);
        $this->failNewRun($project, 3, 'first');

        app(ProjectScheduler::class)->evaluateDueProjects();
        $this->failNewRun($project, 4, 'second');
        $this->assertSame(ProjectStatus::Active, $stale->status);
        app(StopProjectAfterFailuresAction::class)->execute($stale, 4);

        $this->assertSame(ProjectStatus::Failed, $stale->status);
        $this->assertSame(1, $this->notices()->count());
        Notification::assertSentToTimes($this->creator, AlertEmailNotification::class, 1);
    }

    public function test_no_notice_below_the_limit(): void
    {
        $project = $this->makeProject();
        $this->addFailedRuns($project, 1);

        $this->failNewRun($project, 2, 'boom');

        $this->assertSame(ProjectStatus::Active, $this->storedStatus($project));
        $this->assertSame(0, $this->notices()->count());
    }

    public function test_no_notice_for_a_failed_one_shot_project(): void
    {
        $project = Project::factory()->active()->create([
            'team_id' => $this->team->id,
            'user_id' => $this->creator->id,
        ]);
        $this->addFailedRuns($project, 2);

        $this->failNewRun($project, 3, 'boom');

        $this->assertSame(ProjectStatus::Failed, $this->storedStatus($project));
        $this->assertSame(0, $this->notices()->count());
    }

    public function test_a_late_failure_of_an_archived_project_sends_nothing(): void
    {
        $project = $this->makeProject(['status' => ProjectStatus::Archived]);
        $this->addFailedRuns($project, 2);

        $this->failNewRun($project, 3, 'boom');

        $this->assertSame(ProjectStatus::Failed, $this->storedStatus($project));
        $this->assertSame(0, $this->notices()->count());
    }

    public function test_the_notice_ignores_the_project_on_failure_switch(): void
    {
        $project = $this->makeProject(['notification_config' => ['on_failure' => false]]);
        $this->addFailedRuns($project, 2);

        $this->failNewRun($project, 3, 'boom');

        $this->assertSame(1, $this->notices()->count());
    }

    public function test_switched_off_channels_are_respected(): void
    {
        $this->creator->update(['notification_preferences' => [self::TYPE => ['mail']]]);
        $project = $this->makeProject();
        $this->addFailedRuns($project, 3);

        app(ProjectScheduler::class)->evaluateDueProjects();

        $this->assertSame(0, $this->notices()->count());
        Queue::assertNotPushed(SendPushNotificationJob::class);
        Notification::assertSentToTimes($this->creator, AlertEmailNotification::class, 1);
    }

    public function test_the_last_error_is_redacted(): void
    {
        $project = $this->makeProject();
        $this->addFailedRuns($project, 2);

        $this->failNewRun($project, 3, 'Cannot connect to postgres://app:hunter2hunter@db:5432/x');

        $body = $this->notices()->sole()->body;
        $this->assertStringContainsString('Last error: Cannot connect to', $body);
        $this->assertStringNotContainsString('hunter2hunter', $body);
    }

    public function test_a_long_last_error_is_shortened(): void
    {
        $project = $this->makeProject();
        $this->addFailedRuns($project, 2);

        $this->failNewRun($project, 3, str_repeat('very long ', 100));

        $body = $this->notices()->sole()->body;
        $this->assertStringEndsWith(' Last error: '.str_repeat('very long ', 20), $body);
    }

    public function test_the_team_owner_is_told_when_the_project_user_left_the_team(): void
    {
        $this->team->users()->detach($this->creator->id);
        $project = $this->makeProject();
        $this->addFailedRuns($project, 3);

        app(ProjectScheduler::class)->evaluateDueProjects();

        $this->assertSame($this->owner->id, $this->notices()->sole()->user_id);
    }

    public function test_a_notification_error_does_not_escape(): void
    {
        $this->mock(NotificationService::class, function (MockInterface $mock) {
            $mock->shouldReceive('notify')->once()->andThrow(new RuntimeException('down'));
        });
        $project = $this->makeProject();
        $this->addFailedRuns($project, 2);

        $this->failNewRun($project, 3, 'boom');

        $this->assertSame(ProjectStatus::Failed, $this->storedStatus($project));
    }

    public function test_failures_from_before_a_restart_no_longer_count(): void
    {
        $project = $this->makeProject(['started_at' => now()->subMinute()]);
        foreach ([10, 11, 12] as $number) {
            $this->addRun($project, $number, ProjectRunStatus::Failed, now()->subDay());
        }

        $this->assertSame(0, $project->consecutiveFailures());

        app(ProjectScheduler::class)->evaluateDueProjects();

        $this->assertSame(ProjectStatus::Active, $this->storedStatus($project));
        Queue::assertPushed(ExecuteProjectRunJob::class, 1);
        $this->assertSame(0, $this->notices()->count());
    }

    public function test_a_restart_after_the_failures_were_counted_keeps_the_project_running(): void
    {
        $project = $this->makeProject();
        $stale = $this->reload($project);
        $project->update(['started_at' => now()]);

        app(StopProjectAfterFailuresAction::class)->execute($stale, 3);

        $this->assertSame(ProjectStatus::Active, $this->storedStatus($project));
        $this->assertSame(0, $this->notices()->count());
    }

    public function test_a_redaction_error_does_not_cost_the_notice(): void
    {
        $this->mock(SecretPatternLibrary::class, function (MockInterface $mock) {
            $mock->shouldReceive('patterns')->andThrow(new RuntimeException('regex failed'));
        });
        $project = $this->makeProject();
        $this->addFailedRuns($project, 2);

        $this->failNewRun($project, 3, 'raw error text');

        $body = $this->notices()->sole()->body;
        $this->assertStringEndsWith(' Last error: '.SecretRedactor::FAILED, $body);
        $this->assertStringNotContainsString('raw error text', $body);
    }

    /** @param  array<string, mixed>  $attributes */
    private function makeProject(array $attributes = []): Project
    {
        $project = Project::factory()->active()->continuous()->create($attributes + [
            'team_id' => $this->team->id,
            'user_id' => $this->creator->id,
            'title' => 'Nightly report',
            'started_at' => now()->subWeek(),
        ]);

        ProjectSchedule::create([
            'project_id' => $project->id,
            'frequency' => 'daily',
            'timezone' => 'UTC',
            'overlap_policy' => 'skip',
            'max_consecutive_failures' => 3,
            'next_run_at' => now()->subMinute(),
        ]);

        return $project;
    }

    private function addRun(Project $project, int $number, ProjectRunStatus $status, \DateTimeInterface $createdAt): ProjectRun
    {
        return ProjectRun::factory()->create([
            'project_id' => $project->id,
            'run_number' => $number,
            'status' => $status,
            'created_at' => $createdAt,
        ]);
    }

    private function addFailedRuns(Project $project, int $count): void
    {
        for ($number = 1; $number <= $count; $number++) {
            $this->addRun($project, $number, ProjectRunStatus::Failed, now()->subHours(10 - $number));
        }
    }

    private function failNewRun(Project $project, int $number, string $error): void
    {
        $run = $this->addRun($project, $number, ProjectRunStatus::Running, now());

        app(FinalizeProjectRunAction::class)->fail($run, 0, $error);
    }

    private function reload(Project $project): Project
    {
        return Project::withoutGlobalScopes()->whereKey($project->id)->firstOrFail();
    }

    private function storedStatus(Project $project): ProjectStatus
    {
        return $this->reload($project)->getAttribute('status');
    }

    /** @return Collection<int, UserNotification> */
    private function notices(): Collection
    {
        return UserNotification::withoutGlobalScopes()->where('type', self::TYPE)->get();
    }
}

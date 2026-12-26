<?php

namespace Tests\Feature\Console;

use App\Domain\Experiment\Enums\ExperimentStatus;
use App\Domain\Experiment\Enums\ExperimentTrack;
use App\Domain\Experiment\Models\Experiment;
use App\Domain\Experiment\Models\PlaybookStep;
use App\Domain\Shared\Models\Team;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

class RecoverStuckUsageLimitStepsTest extends TestCase
{
    use RefreshDatabase;

    private function makeStuckExperiment(\DateTimeInterface $resumeAt): array
    {
        $user = User::factory()->create();
        $team = Team::create([
            'name' => 'Recover Team',
            'slug' => 'recover-'.uniqid(),
            'owner_id' => $user->id,
            'settings' => [],
        ]);
        $experiment = Experiment::withoutGlobalScopes()->create([
            'team_id' => $team->id,
            'user_id' => $user->id,
            'title' => 'Waiting Experiment',
            'thesis' => 'Test',
            'track' => ExperimentTrack::Workflow,
            'status' => ExperimentStatus::Executing,
            'constraints' => [],
        ]);
        $step = PlaybookStep::create([
            'experiment_id' => $experiment->id,
            'order' => 1,
            'status' => 'pending',
            'error_metadata' => ['usage_limit_wait_token' => 'T'],
            'resume_at' => $resumeAt,
        ]);
        Experiment::withoutGlobalScopes()->whereKey($experiment->id)->toBase()
            ->update(['updated_at' => now()->subDay()]);

        return [$experiment, $step];
    }

    public function test_waiting_step_and_its_experiment_are_left_alone(): void
    {
        Bus::fake();
        Notification::fake();
        [$experiment, $step] = $this->makeStuckExperiment(now()->addHours(3));

        $this->artisan('tasks:recover-stuck')
            ->expectsOutputToContain('0 stuck experiment(s)')
            ->assertSuccessful();

        $this->assertSame(ExperimentStatus::Executing, $experiment->fresh()?->status);
        $this->assertSame('pending', $step->fresh()?->status);
    }

    public function test_overdue_wait_goes_through_normal_recovery(): void
    {
        Bus::fake();
        Notification::fake();
        $this->makeStuckExperiment(now()->subMinutes(61));

        $this->artisan('tasks:recover-stuck')
            ->expectsOutputToContain('1 stuck experiment(s)')
            ->assertSuccessful();
    }
}

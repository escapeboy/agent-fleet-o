<?php

namespace Tests\Feature\Domain\Experiment;

use App\Domain\AgentSession\Actions\AppendSessionEventAction;
use App\Domain\AgentSession\Enums\AgentSessionStatus;
use App\Domain\AgentSession\Listeners\MirrorExperimentTransition;
use App\Domain\AgentSession\Models\AgentSession;
use App\Domain\Experiment\Enums\ExperimentStatus;
use App\Domain\Experiment\Enums\ExperimentTrack;
use App\Domain\Experiment\Enums\StageStatus;
use App\Domain\Experiment\Enums\StageType;
use App\Domain\Experiment\Events\ExperimentTransitioned;
use App\Domain\Experiment\Listeners\SendSentryFixPrOpenedEmailListener;
use App\Domain\Experiment\Models\Experiment;
use App\Domain\Experiment\Models\ExperimentStage;
use App\Domain\Shared\Models\Team;
use App\Domain\Signal\Enums\SignalStatus;
use App\Domain\Signal\Models\Signal;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Mail;
use Mockery;
use RuntimeException;
use Tests\TestCase;

class SideEffectListenerResilienceTest extends TestCase
{
    use RefreshDatabase;

    private Team $team;

    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();

        $this->owner = User::factory()->create(['email' => 'owner@example.com']);
        $this->team = Team::factory()->create(['owner_id' => $this->owner->id]);
        $this->owner->update(['current_team_id' => $this->team->id]);
        $this->team->users()->attach($this->owner, ['role' => 'owner']);

        config(['sentry_watchdog.digest_email' => null]);
    }

    private function makeDebugExperiment(): Experiment
    {
        return Experiment::factory()->create([
            'team_id' => $this->team->id,
            'user_id' => $this->owner->id,
            'track' => ExperimentTrack::Debug->value,
            'status' => ExperimentStatus::Building,
            'title' => 'Fix bug: TypeError in a controller',
        ]);
    }

    public function test_sentry_fix_pr_email_failure_is_reported_not_thrown(): void
    {
        Exceptions::fake();
        $experiment = $this->makeDebugExperiment();

        ExperimentStage::create([
            'team_id' => $this->team->id,
            'experiment_id' => $experiment->id,
            'stage' => StageType::Building,
            'iteration' => 1,
            'status' => StageStatus::Completed,
            'started_at' => now()->subMinutes(5),
            'completed_at' => now(),
            'output_snapshot' => [
                'pr_urls' => ['https://github.com/example/repo/pull/1'],
                'summary' => 'Patched a null guard.',
            ],
        ]);

        Signal::create([
            'team_id' => $this->team->id,
            'experiment_id' => $experiment->id,
            'source_type' => 'integration',
            'source_identifier' => 'sentry',
            'project_key' => 'example',
            'payload' => [
                'payload' => ['id' => 'issue-1', 'title' => 'TypeError'],
                'target_repository' => 'example/repo',
            ],
            'content_hash' => hash('sha256', uniqid('resilience-', true)),
            'received_at' => now(),
            'status' => SignalStatus::DelegatedToAgent,
        ]);

        Mail::shouldReceive('to')->andThrow(new RuntimeException('mail transport down'));

        app(SendSentryFixPrOpenedEmailListener::class)->handle(new ExperimentTransitioned(
            experiment: $experiment,
            fromState: ExperimentStatus::Building,
            toState: ExperimentStatus::AwaitingApproval,
        ));

        Exceptions::assertReported(fn (RuntimeException $e) => $e->getMessage() === 'mail transport down');
    }

    public function test_agent_session_mirror_failure_is_reported_not_thrown(): void
    {
        Exceptions::fake();
        $experiment = $this->makeDebugExperiment();

        AgentSession::withoutGlobalScopes()->create([
            'team_id' => $this->team->id,
            'experiment_id' => $experiment->id,
            'status' => AgentSessionStatus::Active,
            'started_at' => now(),
        ]);

        $mock = Mockery::mock(AppendSessionEventAction::class);
        $mock->shouldReceive('execute')->once()->andThrow(new RuntimeException('session log down'));
        $this->app->instance(AppendSessionEventAction::class, $mock);

        app(MirrorExperimentTransition::class)->handle(new ExperimentTransitioned(
            experiment: $experiment,
            fromState: ExperimentStatus::Building,
            toState: ExperimentStatus::AwaitingApproval,
        ));

        Exceptions::assertReported(fn (RuntimeException $e) => $e->getMessage() === 'session log down');
    }
}

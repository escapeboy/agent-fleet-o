<?php

namespace Tests\Feature\Infrastructure\AI\LoopDetection;

use App\Domain\Agent\Models\Agent;
use App\Domain\Agent\Models\AiRun;
use App\Domain\Experiment\Actions\KillExperimentAction;
use App\Domain\Experiment\Actions\PauseExperimentAction;
use App\Domain\Experiment\Models\Experiment;
use App\Domain\Shared\Models\Team;
use App\Domain\Shared\Services\NotificationService;
use App\Infrastructure\AI\LoopDetection\Enums\LoopSignalType;
use App\Infrastructure\AI\LoopDetection\Events\AgentLoopDetected;
use App\Infrastructure\AI\LoopDetection\Listeners\HandleAgentLoop;
use App\Infrastructure\AI\LoopDetection\LoopSignal;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Tests\TestCase;

class HandleAgentLoopSentryDedupeTest extends TestCase
{
    use RefreshDatabase;

    /** @var array<int, string> */
    public array $sent = [];

    protected function setUp(): void
    {
        parent::setUp();

        Cache::flush();
        $this->app->instance('sentry', new \stdClass);
        config(['loop_detection.on_trip' => 'alert']);
    }

    private function listener(): HandleAgentLoop
    {
        $test = $this;

        return new class(app(PauseExperimentAction::class), app(KillExperimentAction::class), app(NotificationService::class), $test) extends HandleAgentLoop
        {
            public function __construct($pause, $kill, $notifications, private object $test)
            {
                parent::__construct($pause, $kill, $notifications);
            }

            protected function sendToSentry(string $message): void
            {
                $this->test->sent[] = $message;
            }
        };
    }

    private function event(AiRun $run, LoopSignalType $type = LoopSignalType::SemanticLoop): AgentLoopDetected
    {
        return new AgentLoopDetected($run, new LoopSignal($type, 'reason'));
    }

    public function test_same_experiment_and_type_sends_one_message(): void
    {
        $team = Team::factory()->create();
        $experiment = Experiment::factory()->create(['team_id' => $team->id]);
        $a = AiRun::factory()->create(['team_id' => $team->id, 'experiment_id' => $experiment->id]);
        $b = AiRun::factory()->create(['team_id' => $team->id, 'experiment_id' => $experiment->id]);

        $listener = $this->listener();
        $listener->handle($this->event($a));
        $listener->handle($this->event($b));

        $this->assertCount(1, $this->sent);
    }

    public function test_different_type_or_experiment_sends_its_own_message(): void
    {
        $team = Team::factory()->create();
        $e1 = Experiment::factory()->create(['team_id' => $team->id]);
        $e2 = Experiment::factory()->create(['team_id' => $team->id]);
        $r1 = AiRun::factory()->create(['team_id' => $team->id, 'experiment_id' => $e1->id]);
        $r2 = AiRun::factory()->create(['team_id' => $team->id, 'experiment_id' => $e2->id]);

        $listener = $this->listener();
        $listener->handle($this->event($r1));
        $listener->handle($this->event($r1, LoopSignalType::Stall));
        $listener->handle($this->event($r2));

        $this->assertCount(3, $this->sent);
    }

    public function test_agent_only_runs_are_deduped_and_notifications_still_sent(): void
    {
        $team = Team::factory()->create();
        $agent = Agent::factory()->create(['team_id' => $team->id]);
        $a = AiRun::factory()->create(['team_id' => $team->id, 'experiment_id' => null, 'agent_id' => $agent->id]);
        $b = AiRun::factory()->create(['team_id' => $team->id, 'experiment_id' => null, 'agent_id' => $agent->id]);

        $notifications = \Mockery::mock(NotificationService::class);
        $notifications->shouldReceive('notifyTeam')->twice();
        $test = $this;
        $listener = new class(app(PauseExperimentAction::class), app(KillExperimentAction::class), $notifications, $test) extends HandleAgentLoop
        {
            public function __construct($pause, $kill, $notifications, private object $test)
            {
                parent::__construct($pause, $kill, $notifications);
            }

            protected function sendToSentry(string $message): void
            {
                $this->test->sent[] = $message;
            }
        };

        $listener->handle($this->event($a));
        $listener->handle($this->event($b));

        $this->assertCount(1, $this->sent);
    }
}

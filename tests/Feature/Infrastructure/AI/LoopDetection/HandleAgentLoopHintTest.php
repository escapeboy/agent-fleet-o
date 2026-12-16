<?php

namespace Tests\Feature\Infrastructure\AI\LoopDetection;

use App\Domain\Agent\Models\Agent;
use App\Domain\Agent\Models\AiRun;
use App\Domain\Experiment\Actions\KillExperimentAction;
use App\Domain\Experiment\Actions\PauseExperimentAction;
use App\Domain\Shared\Models\Team;
use App\Domain\Shared\Services\NotificationService;
use App\Infrastructure\AI\LoopDetection\Enums\LoopSignalType;
use App\Infrastructure\AI\LoopDetection\Events\AgentLoopDetected;
use App\Infrastructure\AI\LoopDetection\Listeners\HandleAgentLoop;
use App\Infrastructure\AI\LoopDetection\LoopSignal;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Mockery;
use Mockery\MockInterface;
use Tests\TestCase;

class HandleAgentLoopHintTest extends TestCase
{
    use RefreshDatabase;

    public function test_alert_includes_hint_and_agent_link_for_agent_only_run(): void
    {
        config(['loop_detection.on_trip' => 'alert']);

        $team = Team::factory()->create();
        $agent = Agent::factory()->create(['team_id' => $team->id]);
        $run = AiRun::factory()->create(['team_id' => $team->id, 'experiment_id' => null, 'agent_id' => $agent->id]);

        $hint = LoopSignalType::SemanticLoop->hint();

        /** @var NotificationService&MockInterface $notifications */
        $notifications = Mockery::mock(NotificationService::class);
        $notifications->shouldReceive('notifyTeam')
            ->once()
            ->withArgs(function ($teamId, $type, $title, $body, $actionUrl, $data) use ($hint, $agent) {
                return ($data['hint'] ?? null) === $hint
                    && str_contains($body, $hint)
                    && $actionUrl === '/agents/'.$agent->id;
            });

        $listener = new HandleAgentLoop(
            app(PauseExperimentAction::class),
            app(KillExperimentAction::class),
            $notifications,
        );

        $listener->handle(new AgentLoopDetected($run, new LoopSignal(LoopSignalType::SemanticLoop, 'same prompt')));
    }
}

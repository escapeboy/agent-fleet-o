<?php

namespace Tests\Unit\Domain\Experiment;

use App\Domain\Experiment\Enums\ExperimentStatus;
use App\Domain\Experiment\Exceptions\InvalidExperimentTransitionException;
use App\Domain\Experiment\Models\Experiment;
use App\Domain\Experiment\States\ExperimentStateMachine;
use App\Mcp\DeadlineContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use InvalidArgumentException;
use Tests\TestCase;

class ExperimentStateMachineTransitionExceptionTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->app->instance(DeadlineContext::class, new class extends DeadlineContext
        {
            public function assertNotExpired(): void {}
        });
    }

    public function test_invalid_transition_throws_typed_exception_with_allowed_transitions(): void
    {
        $experiment = Experiment::factory()->create([
            'status' => ExperimentStatus::Draft,
        ]);

        try {
            (new ExperimentStateMachine)->validate($experiment, ExperimentStatus::Completed);
            $this->fail('Expected InvalidExperimentTransitionException');
        } catch (InvalidExperimentTransitionException $e) {
            $this->assertInstanceOf(InvalidArgumentException::class, $e);
            $this->assertSame(
                "Invalid transition from [draft] to [completed] for experiment [{$experiment->id}].",
                $e->getMessage(),
            );
            $this->assertSame(ExperimentStatus::Draft, $e->fromStatus());
            $this->assertSame(ExperimentStatus::Completed, $e->toStatus());

            $allowed = $e->allowedTransitions();
            $this->assertContains(ExperimentStatus::Scoring, $allowed);
            $this->assertContains(ExperimentStatus::Killed, $allowed);
            $this->assertNotContains(ExperimentStatus::Completed, $allowed);
        }
    }
}

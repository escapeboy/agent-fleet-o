<?php

namespace Tests\Unit\Domain\Experiment;

use App\Domain\Experiment\Enums\ExperimentStatus;
use App\Domain\Experiment\Exceptions\InvalidExperimentTransitionException;
use App\Domain\Experiment\Models\Experiment;
use App\Domain\Experiment\States\ExperimentStateMachine;
use App\Domain\Experiment\States\ExperimentTransitionMap;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use InvalidArgumentException;
use Tests\TestCase;

class ExperimentStateMachineTransitionExceptionTest extends TestCase
{
    use RefreshDatabase;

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

    public function test_allowed_transitions_mirror_the_transition_map(): void
    {
        $e = new InvalidExperimentTransitionException('blocked', ExperimentStatus::Draft, ExperimentStatus::Executing);

        $this->assertSame(
            array_values(ExperimentTransitionMap::allowedTransitions(ExperimentStatus::Draft)),
            $e->allowedTransitions(),
        );
        $this->assertContains(ExperimentStatus::Executing, $e->allowedTransitions());
    }

    public function test_renders_422_on_mcp_paths_without_json_accept_header(): void
    {
        $e = new InvalidExperimentTransitionException('blocked', ExperimentStatus::Draft, ExperimentStatus::Completed);

        foreach (['/mcp', '/mcp/full'] as $path) {
            $response = $e->render(Request::create($path, 'POST'));

            $this->assertNotNull($response, "Expected a JSON response for {$path}");
            $this->assertSame(422, $response->getStatusCode());
            $this->assertSame('invalid_transition', $response->getData(true)['error']);
            $this->assertSame('draft', $response->getData(true)['current_status']);
        }
    }

    public function test_does_not_render_for_web_requests(): void
    {
        $e = new InvalidExperimentTransitionException('blocked', ExperimentStatus::Draft, ExperimentStatus::Completed);

        $this->assertNull($e->render(Request::create('/experiments/abc', 'POST')));
    }
}

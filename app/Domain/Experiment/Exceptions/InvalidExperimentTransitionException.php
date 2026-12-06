<?php

namespace App\Domain\Experiment\Exceptions;

use App\Domain\Experiment\Enums\ExperimentStatus;
use App\Domain\Experiment\States\ExperimentTransitionMap;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use InvalidArgumentException;

/**
 * Thrown when the experiment state machine rejects a transition (not allowed
 * from the current status, a retry/iteration/rejection-cycle limit reached,
 * or a failed prerequisite). Renders itself as a 422 on API/JSON requests.
 */
class InvalidExperimentTransitionException extends InvalidArgumentException
{
    public function __construct(
        string $message,
        private readonly ExperimentStatus $from,
        private readonly ExperimentStatus $to,
    ) {
        parent::__construct($message);
    }

    public function fromStatus(): ExperimentStatus
    {
        return $this->from;
    }

    public function toStatus(): ExperimentStatus
    {
        return $this->to;
    }

    /**
     * Statuses the transition map allows from the current one.
     *
     * @return list<ExperimentStatus>
     */
    public function allowedTransitions(): array
    {
        return array_values(ExperimentTransitionMap::allowedTransitions($this->from));
    }

    public function render(Request $request): ?JsonResponse
    {
        $isApiRequest = $request->is('api/*')
            || $request->is('v1/*')
            || $request->is('mcp')
            || $request->is('mcp/*')
            || $request->expectsJson();

        if (! $isApiRequest) {
            return null;
        }

        return response()->json([
            'message' => $this->getMessage(),
            'error' => 'invalid_transition',
            'current_status' => $this->from->value,
            'allowed_transitions' => array_map(
                static fn (ExperimentStatus $status): string => $status->value,
                $this->allowedTransitions(),
            ),
        ], 422);
    }
}

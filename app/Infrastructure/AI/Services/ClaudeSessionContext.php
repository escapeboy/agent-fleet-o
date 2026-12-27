<?php

namespace App\Infrastructure\AI\Services;

use Carbon\CarbonImmutable;

/**
 * Mutable per-job holder for a crew task's Claude Code session, keyed by
 * agent id. Bound with app()->scoped() so it is flushed between queue jobs.
 *
 * ExecuteCrewTaskJob sets the session stored on the task (if any) before the
 * agent runs. LocalAgentGateway reads it to resume that session on a retry
 * and records the session id of the run it just made, so the job can store it.
 *
 * A stored session is resumed only when its hash (system prompt, working
 * directory, model) matches the current run; see hash().
 *
 * It also carries a reached Claude Code usage limit (and its reset time, if
 * known) back to ExecuteCrewTaskJob, so the job can wait for the reset
 * instead of failing the task; see recordRateLimit().
 */
class ClaudeSessionContext
{
    public ?string $agentId = null;

    public bool $rateLimited = false;

    public ?CarbonImmutable $rateLimitResetsAt = null;

    public ?string $storedSessionId = null;

    public ?string $storedHash = null;

    public ?string $resultSessionId = null;

    public ?string $resultHash = null;

    /**
     * Run $fn with the stored session set for $agentId and restore the
     * previous values afterwards. The result fields start empty.
     */
    public function with(string $agentId, ?string $storedSessionId, ?string $storedHash, callable $fn): mixed
    {
        $previous = [
            $this->agentId,
            $this->storedSessionId,
            $this->storedHash,
            $this->resultSessionId,
            $this->resultHash,
            $this->rateLimited,
            $this->rateLimitResetsAt,
        ];

        $this->agentId = $agentId;
        $this->storedSessionId = $storedSessionId !== '' ? $storedSessionId : null;
        $this->storedHash = $storedHash !== '' ? $storedHash : null;
        $this->resultSessionId = null;
        $this->resultHash = null;
        $this->rateLimited = false;
        $this->rateLimitResetsAt = null;

        try {
            return $fn();
        } finally {
            [
                $this->agentId,
                $this->storedSessionId,
                $this->storedHash,
                $this->resultSessionId,
                $this->resultHash,
                $this->rateLimited,
                $this->rateLimitResetsAt,
            ] = $previous;
        }
    }

    /**
     * Run $fn so that a reached usage limit is recorded, without persisting
     * or resuming a session: the key is not an agent id, so activeFor() stays
     * false.
     */
    public function watchRateLimit(callable $fn): mixed
    {
        return $this->with('usage-limit-watch', null, null, $fn);
    }

    /**
     * Note that the run hit a Claude Code usage limit, resetting at
     * $resetsAt (null when the reset time is unknown).
     */
    public function recordRateLimit(?CarbonImmutable $resetsAt): void
    {
        $this->rateLimited = true;
        $this->rateLimitResetsAt = $resetsAt;
    }

    public function activeFor(?string $agentId): bool
    {
        return $agentId !== null && $this->agentId !== null && $agentId === $this->agentId;
    }

    public function record(string $sessionId, string $hash): void
    {
        $this->resultSessionId = $sessionId;
        $this->resultHash = $hash;
    }

    /**
     * Fingerprint of what a Claude Code session was started with. A stored
     * session is only resumed when this is unchanged.
     */
    public static function hash(string $systemPrompt, string $workdir, ?string $model): string
    {
        return hash('sha256', (string) json_encode([$systemPrompt, $workdir, $model], JSON_INVALID_UTF8_SUBSTITUTE));
    }
}

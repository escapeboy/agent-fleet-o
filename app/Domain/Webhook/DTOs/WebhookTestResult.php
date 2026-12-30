<?php

namespace App\Domain\Webhook\DTOs;

final readonly class WebhookTestResult
{
    public function __construct(
        public bool $ok,
        public ?int $httpStatus,
        public ?int $durationMs,
        public string $message,
        public ?int $retryAfterSeconds = null,
    ) {}

    /**
     * @return array{ok: bool, http_status: int|null, duration_ms: int|null, message: string}
     */
    public function toArray(): array
    {
        return [
            'ok' => $this->ok,
            'http_status' => $this->httpStatus,
            'duration_ms' => $this->durationMs,
            'message' => $this->message,
        ];
    }
}

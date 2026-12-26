<?php

namespace App\Domain\Tool\DTOs;

readonly class ToolConnectionCheckResult
{
    public function __construct(
        public bool $healthy,
        /** Redacted failure reason. */
        public ?string $error = null,
        /** A ToolDefinitionPinner outcome constant; null when definitions were not synced. */
        public ?string $definitionsOutcome = null,
    ) {}
}

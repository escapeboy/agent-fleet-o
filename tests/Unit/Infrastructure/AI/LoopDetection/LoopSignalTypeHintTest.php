<?php

namespace Tests\Unit\Infrastructure\AI\LoopDetection;

use App\Infrastructure\AI\LoopDetection\Enums\LoopSignalType;
use PHPUnit\Framework\TestCase;

class LoopSignalTypeHintTest extends TestCase
{
    public function test_semantic_loop_hint_names_a_fix(): void
    {
        $hint = LoopSignalType::SemanticLoop->hint();

        $this->assertNotSame('', $hint);
        $this->assertStringContainsString('stop condition', $hint);
        $this->assertStringContainsString('max steps', $hint);
    }

    public function test_stall_and_runaway_have_hints(): void
    {
        $this->assertNotSame('', LoopSignalType::Stall->hint());
        $this->assertNotSame('', LoopSignalType::Runaway->hint());
        $this->assertStringContainsString('max steps', LoopSignalType::Runaway->hint());
    }

    public function test_none_has_empty_hint(): void
    {
        $this->assertSame('', LoopSignalType::None->hint());
    }
}

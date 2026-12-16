<?php

namespace App\Infrastructure\AI\LoopDetection\Enums;

enum LoopSignalType: string
{
    case None = 'none';
    case SemanticLoop = 'semantic_loop';
    case Runaway = 'runaway';
    case Stall = 'stall';

    /**
     * Short user-facing advice on the likely cause and what to change.
     */
    public function hint(): string
    {
        return match ($this) {
            self::SemanticLoop => 'The agent keeps sending nearly the same prompt. Add a clear stop condition or success criterion to its goal or instructions, check that the tool results it relies on actually change between turns, and lower its max steps.',
            self::Stall => 'The same output was repeated. Make sure the agent\'s tools return new data, and say in its instructions when to stop.',
            self::Runaway => 'The agent ran too many turns in a short window. Lower its max steps or add a budget cap, and check for retry loops on failing tools.',
            self::None => '',
        };
    }
}

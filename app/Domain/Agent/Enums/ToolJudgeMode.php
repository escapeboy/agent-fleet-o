<?php

namespace App\Domain\Agent\Enums;

use App\Domain\Agent\Models\Agent;

/**
 * What happens to a shell, file-write or SSH call the second-model judge does
 * not explicitly allow. Stored in agents.config; no key means no judge.
 */
enum ToolJudgeMode: string
{
    case Approval = 'approval';
    case Block = 'block';

    public const CONFIG_KEY = 'tool_judge';

    public static function fromAgent(Agent $agent): ?self
    {
        $value = $agent->config[self::CONFIG_KEY] ?? null;

        return is_string($value) ? self::tryFrom($value) : null;
    }
}

<?php

namespace App\Infrastructure\AI\Exceptions;

/**
 * A local agent (Claude Code) could not run because the selected model does
 * not exist or the account has no access to it. Retrying with the same model
 * cannot succeed: the operator has to change the model in the agent settings.
 */
class LocalAgentModelUnavailableException extends LocalAgentErrorResultException
{
    public function __construct(
        string $agentName,
        string $subtype,
        string $detail,
        public readonly ?string $model = null,
    ) {
        $which = $model !== null && $model !== '' ? "the model '{$model}'" : 'the selected model';

        parent::__construct(
            $agentName,
            $subtype,
            $detail,
            "Local agent '{$agentName}' cannot use {$which}: Claude Code says it does not exist or this account has no access to it. "
            ."Change the model in the agent's settings, e.g. to the stable names 'sonnet', 'opus' or 'haiku'. "
            .mb_substr($detail, 0, 300),
        );
    }
}

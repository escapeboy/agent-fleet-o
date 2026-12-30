<?php

namespace App\Mcp\Tools\Compact;

use App\Mcp\Tools\Webhook\WebhookCreateTool;
use App\Mcp\Tools\Webhook\WebhookDeleteTool;
use App\Mcp\Tools\Webhook\WebhookGetTool;
use App\Mcp\Tools\Webhook\WebhookListTool;
use App\Mcp\Tools\Webhook\WebhookTestTool;
use App\Mcp\Tools\Webhook\WebhookUpdateTool;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;

#[IsDestructive]
class WebhookManageTool extends CompactTool
{
    protected string $name = 'webhook_manage';

    protected string $description = <<<'TXT'
Outbound webhook endpoints — URLs the platform POSTs to when subscribed events fire (experiment.completed, crew.execution.completed, crew.execution.failed, etc.). Each delivery is HMAC-signed with the configured `secret` (header: `X-FleetQ-Signature`). Failed deliveries retry with exponential backoff up to 24h. `audit.entry.created` streams every team audit entry as an OCSF record (SIEM stream); it is opt-in and not covered by `*`.

Actions:
- list (read) — all webhooks for the team.
- create (write) — url, events[] (array of event names), secret (used for HMAC signing; show once).
- update (write) — webhook_id + any creatable field. Updating `secret` invalidates the old one immediately.
- delete (DESTRUCTIVE) — webhook_id. In-flight deliveries are cancelled.
- get (read) — webhook_id. Delivery config and failure counters; never the signing secret.
- test (write) — webhook_id. Sends one signed `webhook.test` event now and returns the HTTP status; receivers should accept this event. Limited to 10 per minute per team.
TXT;

    protected function toolMap(): array
    {
        return [
            'list' => WebhookListTool::class,
            'get' => WebhookGetTool::class,
            'create' => WebhookCreateTool::class,
            'update' => WebhookUpdateTool::class,
            'delete' => WebhookDeleteTool::class,
            'test' => WebhookTestTool::class,
        ];
    }
}

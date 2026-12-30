<?php

namespace App\Mcp\Tools\Webhook;

use App\Domain\Webhook\Models\WebhookEndpoint;
use App\Domain\Webhook\Rules\PublicWebhookUrl;
use App\Mcp\Attributes\AssistantTool;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Str;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;

#[IsDestructive]
#[AssistantTool('write')]
class WebhookCreateTool extends Tool
{
    protected string $name = 'webhook_create';

    protected string $description = 'Create a webhook endpoint. Events: experiment.completed, experiment.failed, project.run.completed, project.run.failed, approval.pending, approval.expiring, budget.warning, agent.session.completed, agent.session.failed, agent.session.cancelled, agent.session.needs_input, crew.execution.completed, crew.execution.failed, audit.entry.created (OCSF audit stream, opt-in), or * for all except audit.entry.created, which must be listed by name.';

    public function schema(JsonSchema $schema): array
    {
        return [
            'name' => $schema->string()->description('Display name for the webhook')->required(),
            'url' => $schema->string()->description('URL to receive webhook payloads')->required(),
            'events' => $schema->array()
                ->description('Event types to subscribe to')
                ->items($schema->string())
                ->required(),
            'secret' => $schema->string()->description('HMAC secret (auto-generated if omitted)'),
        ];
    }

    public function handle(Request $request): Response
    {
        $request->validate(['url' => ['bail', 'required', 'url', 'max:2048', new PublicWebhookUrl]]);

        $teamId = (app()->bound('mcp.team_id') ? app('mcp.team_id') : null);

        $endpoint = WebhookEndpoint::create([
            'team_id' => $teamId,
            'name' => $request->get('name'),
            'url' => $request->get('url'),
            'events' => $request->get('events'),
            'secret' => $request->get('secret', Str::random(64)),
            'retry_config' => ['max_retries' => 3, 'backoff' => 'exponential'],
        ]);

        return Response::text(json_encode([
            'id' => $endpoint->id,
            'name' => $endpoint->name,
            'url' => $endpoint->url,
            'events' => $endpoint->events,
            'is_active' => $endpoint->is_active,
        ]));
    }
}

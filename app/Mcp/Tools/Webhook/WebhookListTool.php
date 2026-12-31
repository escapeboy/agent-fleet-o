<?php

namespace App\Mcp\Tools\Webhook;

use App\Domain\Webhook\Models\WebhookEndpoint;
use App\Mcp\Attributes\AssistantTool;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Carbon;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsIdempotent;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[IsReadOnly]
#[IsIdempotent]
#[AssistantTool('read')]
class WebhookListTool extends Tool
{
    protected string $name = 'webhook_list';

    protected string $description = 'List webhook endpoints. Returns id, name, url, events, is_active, failure_count, last_delivery_status, last_delivery_error, last_delivery_at.';

    public function schema(JsonSchema $schema): array
    {
        return [
            'active_only' => $schema->boolean()
                ->description('Only return active endpoints')
                ->default(false),
        ];
    }

    public function handle(Request $request): Response
    {
        $query = WebhookEndpoint::query()->orderBy('name');

        if ($request->get('active_only')) {
            $query->where('is_active', true);
        }

        $endpoints = $query->get();

        return Response::text(json_encode([
            'count' => $endpoints->count(),
            'endpoints' => $endpoints->map(function (WebhookEndpoint $e): array {
                /** @var Carbon|null $lastTriggeredAt */
                $lastTriggeredAt = $e->last_triggered_at;
                /** @var Carbon|null $lastDeliveryAt */
                $lastDeliveryAt = $e->last_delivery_at;

                return [
                    'id' => $e->id,
                    'name' => $e->name,
                    'url' => $e->url,
                    'events' => $e->events,
                    'is_active' => $e->is_active,
                    'failure_count' => $e->failure_count,
                    'last_triggered_at' => $lastTriggeredAt?->toIso8601String(),
                    'last_delivery_status' => $e->getAttribute('last_delivery_status'),
                    'last_delivery_error' => $e->getAttribute('last_delivery_error'),
                    'last_delivery_at' => $lastDeliveryAt?->toIso8601String(),
                ];
            })->toArray(),
        ]));
    }
}

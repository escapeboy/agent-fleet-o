<?php

namespace App\Http\Resources\Api\V1;

use App\Domain\Webhook\Models\WebhookEndpoint;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Carbon;

/** @mixin WebhookEndpoint */
class WebhookEndpointResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        /** @var Carbon|null $lastDeliveryAt */
        $lastDeliveryAt = $this->last_delivery_at;

        return [
            'id' => $this->id,
            'name' => $this->name,
            'url' => $this->url,
            'events' => $this->events,
            'headers' => $this->headers,
            'retry_config' => $this->retry_config,
            'is_active' => $this->is_active,
            'failure_count' => $this->failure_count,
            'last_triggered_at' => $this->last_triggered_at?->toISOString(),
            'last_delivery_status' => $this->last_delivery_status,
            'last_delivery_error' => $this->last_delivery_error,
            'last_delivery_at' => $lastDeliveryAt?->toISOString(),
            'created_at' => $this->created_at->toISOString(),
            'updated_at' => $this->updated_at->toISOString(),
        ];
    }
}

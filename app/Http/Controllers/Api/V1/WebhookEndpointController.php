<?php

namespace App\Http\Controllers\Api\V1;

use App\Domain\Webhook\Actions\SendTestWebhookAction;
use App\Domain\Webhook\Enums\WebhookEvent;
use App\Domain\Webhook\Models\WebhookEndpoint;
use App\Domain\Webhook\Rules\PublicWebhookUrl;
use App\Http\Controllers\Controller;
use App\Http\Resources\Api\V1\WebhookEndpointResource;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Spatie\QueryBuilder\QueryBuilder;

/**
 * @tags Webhooks
 */
class WebhookEndpointController extends Controller
{
    public function index(Request $request): AnonymousResourceCollection
    {
        $endpoints = QueryBuilder::for(WebhookEndpoint::class)
            ->allowedFilters('is_active')
            ->allowedSorts('created_at', 'name')
            ->defaultSort('-created_at')
            ->cursorPaginate(min((int) $request->input('per_page', 15), 100));

        return WebhookEndpointResource::collection($endpoints);
    }

    public function show(WebhookEndpoint $webhookEndpoint): WebhookEndpointResource
    {
        return new WebhookEndpointResource($webhookEndpoint);
    }

    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'name' => 'required|string|max:255',
            'url' => ['bail', 'required', 'url', 'max:2048', new PublicWebhookUrl],
            'events' => 'required|array|min:1',
            'events.*' => 'in:'.implode(',', array_column(WebhookEvent::cases(), 'value')).',*',
            'secret' => 'nullable|string|max:255',
            'headers' => 'nullable|array',
            'retry_config' => 'nullable|array',
            'retry_config.max_retries' => 'nullable|integer|min:0|max:10',
        ]);

        $endpoint = WebhookEndpoint::create([
            'team_id' => $request->user()->current_team_id,
            'name' => $validated['name'],
            'url' => $validated['url'],
            'events' => $validated['events'],
            'secret' => $validated['secret'] ?? Str::random(64),
            'headers' => $validated['headers'] ?? null,
            'retry_config' => $validated['retry_config'] ?? ['max_retries' => 3, 'backoff' => 'exponential'],
        ]);

        return (new WebhookEndpointResource($endpoint))
            ->response()
            ->setStatusCode(201);
    }

    public function update(Request $request, WebhookEndpoint $webhookEndpoint): WebhookEndpointResource
    {
        $validated = $request->validate([
            'name' => 'sometimes|string|max:255',
            'url' => ['bail', 'sometimes', 'url', 'max:2048', new PublicWebhookUrl],
            'events' => 'sometimes|array|min:1',
            'events.*' => 'in:'.implode(',', array_column(WebhookEvent::cases(), 'value')).',*',
            'is_active' => 'sometimes|boolean',
            'headers' => 'nullable|array',
            'retry_config' => 'nullable|array',
        ]);

        $webhookEndpoint->update($validated);

        return new WebhookEndpointResource($webhookEndpoint->fresh());
    }

    /**
     * Send a signed `webhook.test` event to the endpoint.
     *
     * Returns 200 when the receiver answered 2xx, 422 when the test failed and
     * 429 when the team's test limit is reached.
     */
    public function test(WebhookEndpoint $webhookEndpoint, SendTestWebhookAction $action): JsonResponse
    {
        Gate::authorize('manage-team');

        $result = $action->execute($webhookEndpoint);

        if ($result->retryAfterSeconds !== null) {
            return response()->json($result->toArray(), 429, ['Retry-After' => $result->retryAfterSeconds]);
        }

        return response()->json($result->toArray(), $result->ok ? 200 : 422);
    }

    /**
     * @response 204
     */
    public function destroy(WebhookEndpoint $webhookEndpoint): JsonResponse
    {
        $webhookEndpoint->delete();

        return response()->json(null, 204);
    }
}

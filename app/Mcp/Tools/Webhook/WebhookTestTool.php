<?php

namespace App\Mcp\Tools\Webhook;

use App\Domain\Webhook\Actions\SendTestWebhookAction;
use App\Domain\Webhook\Models\WebhookEndpoint;
use App\Mcp\Attributes\AssistantTool;
use App\Mcp\Concerns\HasStructuredErrors;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;

#[IsDestructive]
#[AssistantTool('write')]
class WebhookTestTool extends Tool
{
    use HasStructuredErrors;

    protected string $name = 'webhook_test';

    protected string $description = 'Send a signed webhook.test event to one webhook endpoint and return the HTTP status. Limited to 10 test events per minute per team.';

    public function schema(JsonSchema $schema): array
    {
        return [
            'webhook_id' => $schema->string()
                ->description('The webhook endpoint UUID')
                ->required(),
        ];
    }

    public function handle(Request $request, SendTestWebhookAction $action): Response
    {
        $validated = $request->validate([
            'webhook_id' => 'required|string',
        ]);

        $teamId = (app()->bound('mcp.team_id') ? app('mcp.team_id') : null) ?? auth()->user()?->current_team_id;
        if (! $teamId) {
            return $this->permissionDeniedError('No current team.');
        }
        $endpoint = WebhookEndpoint::withoutGlobalScopes()->where('team_id', $teamId)->find($validated['webhook_id']);

        if (! $endpoint) {
            return $this->notFoundError('webhook endpoint');
        }

        $result = $action->execute($endpoint);

        if ($result->retryAfterSeconds !== null) {
            return $this->resourceExhaustedError($result->message, $result->retryAfterSeconds * 1000);
        }

        return Response::text(json_encode($result->toArray()));
    }
}

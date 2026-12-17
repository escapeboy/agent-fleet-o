<?php

namespace App\Mcp\Tools\Shared;

use App\Domain\Shared\Models\TeamProviderCredential;
use App\Mcp\Attributes\AssistantTool;
use App\Mcp\Concerns\HasStructuredErrors;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Facades\Auth;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;

#[IsDestructive]
#[AssistantTool('write')]
class TeamByokCredentialManageTool extends Tool
{
    use HasStructuredErrors;

    protected string $name = 'team_byok_credential_manage';

    protected string $description = 'Manage BYOK (Bring Your Own Key) LLM API credentials for the team. List configured providers, set an API key (optionally with up to 5 backup keys for anthropic, openai or google: on a 429 or 401 the gateway switches to a backup automatically, and after a 401 the backup becomes the main key), or delete a provider credential. SECURITY: API keys are never returned after being stored.';

    public function schema(JsonSchema $schema): array
    {
        return [
            'action' => $schema->string()
                ->description('Action to perform: list, set, delete')
                ->enum(['list', 'set', 'delete'])
                ->required(),
            'provider' => $schema->string()
                ->description('LLM provider name (e.g. anthropic, openai, google). Required for set and delete.'),
            'api_key' => $schema->string()
                ->description('The API key to store (for set action only). Will be encrypted at rest and never returned.'),
            'backup_api_keys' => $schema->array()
                ->items($schema->string())
                ->description('Backup API keys (set action only, max 5). Omit to keep the stored backups; pass an empty array to clear them.'),
        ];
    }

    public function handle(Request $request): Response
    {
        $user = Auth::user();
        $teamId = (app()->bound('mcp.team_id') ? app('mcp.team_id') : null) ?? $user?->current_team_id;

        if (! $teamId) {
            return $this->permissionDeniedError('No current team.');
        }

        $action = $request->get('action');

        return match ($action) {
            'list' => $this->listCredentials($teamId),
            'set' => $this->setCredential($teamId, $request),
            'delete' => $this->deleteCredential($teamId, $request),
            default => $this->invalidArgumentError("Unknown action: {$action}"),
        };
    }

    private function listCredentials(string $teamId): Response
    {
        $credentials = TeamProviderCredential::where('team_id', $teamId)
            ->get(['id', 'team_id', 'provider', 'credentials', 'is_active', 'updated_at']);

        return Response::text(json_encode([
            'count' => $credentials->count(),
            'providers' => $credentials->map(fn ($c) => [
                'id' => $c->id,
                'provider' => $c->provider,
                'is_active' => $c->is_active,
                'backup_key_count' => $c->backupKeyCount(),
                'configured_at' => $c->updated_at?->toIso8601String(),
                'note' => 'API key is stored encrypted and cannot be retrieved.',
            ])->toArray(),
        ]));
    }

    private function setCredential(string $teamId, Request $request): Response
    {
        $provider = $request->get('provider');
        $apiKey = is_string($request->get('api_key')) ? trim($request->get('api_key')) : null;
        $backupInput = $request->get('backup_api_keys');

        if (! $provider) {
            return $this->invalidArgumentError('provider is required for set action.');
        }

        if (! $apiKey) {
            return $this->invalidArgumentError('api_key is required for set action.');
        }

        $credentials = ['api_key' => $apiKey];

        if ($backupInput !== null) {
            if (! is_array($backupInput)) {
                return $this->invalidArgumentError('backup_api_keys must be an array of strings.');
            }
            if (count($backupInput) > 5) {
                return $this->invalidArgumentError('backup_api_keys accepts at most 5 keys.');
            }

            $backups = [];
            foreach ($backupInput as $key) {
                $key = is_string($key) ? trim($key) : '';
                if ($key === '') {
                    return $this->invalidArgumentError('backup_api_keys must not contain empty keys.');
                }
                if ($key === $apiKey) {
                    return $this->invalidArgumentError('backup_api_keys must not repeat the main api_key.');
                }
                if (! in_array($key, $backups, true)) {
                    $backups[] = $key;
                }
            }

            if ($backups !== []) {
                $credentials['backup_api_keys'] = $backups;
            }
        } else {
            $existing = TeamProviderCredential::where('team_id', $teamId)
                ->where('provider', $provider)
                ->first();
            $existingBackups = $existing?->credentialData()['backup_api_keys'] ?? [];
            $kept = array_values(array_filter(
                is_array($existingBackups) ? $existingBackups : [],
                fn ($key) => is_string($key) && $key !== '' && $key !== $apiKey,
            ));
            if ($kept !== []) {
                $credentials['backup_api_keys'] = $kept;
            }
        }

        TeamProviderCredential::updateOrCreate(
            ['team_id' => $teamId, 'provider' => $provider],
            [
                'credentials' => $credentials,
                'is_active' => true,
            ],
        );

        $maskedKey = strlen($apiKey) > 8
            ? str_repeat('*', strlen($apiKey) - 4).substr($apiKey, -4)
            : '****';

        return Response::text(json_encode([
            'success' => true,
            'provider' => $provider,
            'masked_key' => $maskedKey,
            'message' => "API key for '{$provider}' has been stored securely. The key will not be shown again.",
        ]));
    }

    private function deleteCredential(string $teamId, Request $request): Response
    {
        $provider = $request->get('provider');

        if (! $provider) {
            return $this->invalidArgumentError('provider is required for delete action.');
        }

        $deleted = TeamProviderCredential::where('team_id', $teamId)
            ->where('provider', $provider)
            ->delete();

        if (! $deleted) {
            return $this->notFoundError('credential for provider', $provider);
        }

        return Response::text(json_encode([
            'success' => true,
            'provider' => $provider,
            'message' => "API key for '{$provider}' has been deleted.",
        ]));
    }
}

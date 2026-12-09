<?php

namespace App\Console\Commands;

use App\Domain\Integration\Actions\RefreshIntegrationCredentialAction;
use App\Domain\Integration\Enums\IntegrationStatus;
use App\Domain\Integration\Models\Integration;
use App\Domain\Tool\Enums\ToolStatus;
use App\Domain\Tool\Enums\ToolType;
use App\Domain\Tool\Models\Tool;
use App\Domain\Tool\Services\McpOAuthClient;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

class RefreshExpiringIntegrationTokens extends Command
{
    protected $signature = 'integrations:refresh-tokens';

    protected $description = 'Refresh OAuth2 tokens for integrations and MCP tools expiring within 10 minutes';

    public function __construct(
        private readonly RefreshIntegrationCredentialAction $refreshAction,
    ) {
        parent::__construct();
    }

    public function handle(): int
    {
        $integrations = Integration::withoutGlobalScopes()
            ->where('status', IntegrationStatus::Active->value)
            ->whereNotNull('credential_id')
            ->get();

        $checked = 0;

        foreach ($integrations as $integration) {
            /** @var Integration $integration */
            $driver = (string) $integration->getAttribute('driver');

            // Skip non-OAuth2 drivers
            if (config("integrations.drivers.{$driver}.auth") !== 'oauth2') {
                continue;
            }

            try {
                $this->refreshAction->execute($integration);
                $checked++;
            } catch (\Throwable $e) {
                Log::error('RefreshExpiringIntegrationTokens: error', [
                    'integration_id' => $integration->getKey(),
                    'driver' => $driver,
                    'error' => $e->getMessage(),
                    'exception' => $e,
                ]);
                $this->error("{$integration->getAttribute('name')}: {$e->getMessage()}");
            }
        }

        if ($checked > 0) {
            $this->info("Checked {$checked} OAuth2 integration(s) for token expiry.");
        } else {
            $this->info('No OAuth2 integrations to refresh.');
        }

        $this->refreshMcpTools();

        return self::SUCCESS;
    }

    /**
     * Refresh MCP HTTP tools connected via MCP-spec OAuth whose access token expires soon.
     */
    private function refreshMcpTools(): void
    {
        $client = app(McpOAuthClient::class);

        $tools = Tool::withoutGlobalScopes()
            ->where('type', ToolType::McpHttp->value)
            ->where('status', ToolStatus::Active->value)
            ->whereNull('deleted_at')
            ->get();

        $refreshed = 0;
        $failed = 0;

        foreach ($tools as $tool) {
            /** @var Tool $tool */
            try {
                $oauth = $client->oauth($tool);

                if (($oauth['status'] ?? null) !== McpOAuthClient::STATUS_CONNECTED
                    || empty($oauth['refresh_token'])
                    || empty($oauth['expires_at'])
                    || ! $client->expiresSoon($oauth, 600)) {
                    continue;
                }

                if ($client->refresh($tool)) {
                    $refreshed++;
                } else {
                    $failed++;
                    $this->error("{$tool->name}: OAuth token refresh failed.");
                }
            } catch (\Throwable $e) {
                $failed++;
                Log::error('RefreshExpiringIntegrationTokens: MCP tool OAuth refresh error', [
                    'tool_id' => $tool->id,
                    'error' => $e->getMessage(),
                    'exception' => $e,
                ]);
                $this->error("{$tool->name}: {$e->getMessage()}");
            }
        }

        if ($refreshed > 0 || $failed > 0) {
            $this->info("Refreshed {$refreshed} MCP tool OAuth token(s), {$failed} failed.");
        } else {
            $this->info('No MCP tool OAuth tokens to refresh.');
        }
    }
}

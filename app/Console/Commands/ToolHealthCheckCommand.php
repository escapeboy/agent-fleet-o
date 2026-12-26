<?php

namespace App\Console\Commands;

use App\Domain\Tool\Actions\CheckToolConnectionAction;
use App\Domain\Tool\Enums\ToolStatus;
use App\Domain\Tool\Enums\ToolType;
use App\Domain\Tool\Models\Tool;
use App\Domain\Tool\Services\ToolDefinitionPinner;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

class ToolHealthCheckCommand extends Command
{
    protected $signature = 'tools:health-check';

    protected $description = 'Check health of active MCP HTTP tools and refresh tool definitions if changed';

    public function handle(CheckToolConnectionAction $checkConnection): int
    {
        // Only check HTTP tools — stdio tools require a running local process
        // and cannot be health-checked without side effects.
        $count = 0;
        $healthy = 0;
        $unreachable = 0;
        $refreshed = 0;

        Tool::withoutGlobalScopes()
            ->where('status', ToolStatus::Active)
            ->where('type', ToolType::McpHttp)
            ->chunk(50, function ($tools) use ($checkConnection, &$count, &$healthy, &$unreachable, &$refreshed) {
                foreach ($tools as $tool) {
                    $count++;

                    try {
                        $result = $checkConnection->execute($tool);

                        if (! $result->healthy) {
                            $unreachable++;

                            Log::debug('ToolHealthCheck: unreachable', [
                                'tool_id' => $tool->id,
                                'tool_name' => $tool->name,
                                'error' => $result->error,
                            ]);

                            continue;
                        }

                        $healthy++;

                        if ($result->definitionsOutcome === ToolDefinitionPinner::APPLIED) {
                            $refreshed++;
                            $this->line("  Refreshed definitions for: {$tool->name}");
                        } elseif ($result->definitionsOutcome === ToolDefinitionPinner::PENDING) {
                            $this->line("  Definitions changed, held for approval: {$tool->name}");
                        }
                    } catch (\Throwable $e) {
                        // One tool must not stop the loop. The message is not logged: it is unredacted.
                        Log::warning('ToolHealthCheck: check failed', [
                            'tool_id' => $tool->id,
                            'exception' => $e::class,
                        ]);
                    }
                }
            });

        $this->info("Health check complete: {$count} tools checked, {$healthy} healthy, {$unreachable} unreachable, {$refreshed} refreshed.");

        return self::SUCCESS;
    }
}

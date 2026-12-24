<?php

use App\Domain\Project\Jobs\DispatchScheduledProjectsJob;
use App\Domain\Signal\Jobs\RefreshExpiringWebhooksJob;
use App\Infrastructure\AI\Jobs\ComputeProviderRankingJob;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// Every 5 minutes: agent tool calls held for approval default to a 30-minute window.
Schedule::command('approvals:expire-stale')->everyFiveMinutes()->withoutOverlapping();
Schedule::command('approvals:remind-expiring')->everyFiveMinutes()->withoutOverlapping(4)->onOneServer();
Schedule::command('memory:audit-proposals')->hourly()->withoutOverlapping(1);
Schedule::command('approvals:auto-approve-on-loop')->everyMinute()->withoutOverlapping(1);
// Temporarily disabled to avoid rate-limiting Google Gemini during experiment runs
// Schedule::command('agents:health-check')->everyFiveMinutes();
Schedule::command('tools:health-check')->everyFiveMinutes()->withoutOverlapping(4);
Schedule::command('tools:refresh-definitions --stale-minutes=60')->hourly();
Schedule::command('bridge:health-check')->everyFiveMinutes()->withoutOverlapping(4);
Schedule::command('bridge:detect-stale')->everyTwoMinutes()->withoutOverlapping(2);
Schedule::command('metrics:aggregate --period=hourly')->hourly();
Schedule::command('metrics:aggregate --period=daily')->dailyAt('01:00');
// Prometheus gauge sampler — runs every minute (Laravel's smallest native interval).
// Counter metrics arrive via event listeners; this command keeps gauges fresh.
Schedule::command('metrics:sample')->everyMinute()->withoutOverlapping(1);
// Hourly: trim the top-N ranking sorted set to bound Redis memory.
Schedule::command('metrics:sample --trim')->hourly();
// Platform alerting: evaluate every minute, dedup via Redis cooldown.
Schedule::command('alerts:check')->everyMinute()->withoutOverlapping(1);
Schedule::command('connectors:poll')->everyFifteenMinutes();
Schedule::command('connectors:poll --driver=http_monitor')->everyFiveMinutes()->withoutOverlapping(5);
Schedule::command('connectors:poll --driver=telegram')->everyMinute()->withoutOverlapping(2);
Schedule::command('connectors:poll --driver=signal_protocol')->everyMinute()->withoutOverlapping(2);
Schedule::command('connectors:poll --driver=matrix')->everyMinute()->withoutOverlapping(2);
Schedule::command('digest:send-weekly')->weeklyOn(1, '09:00');

// Harvest unmatched ErrorTranslator patterns weekly so future dictionary
// expansion is data-driven. Output is appended to a dedicated log file
// for ops review and downstream pipeline processing.
Schedule::command('error-translator:harvest --format=json')
    ->weeklyOn(1, '08:30')
    ->withoutOverlapping(15)
    ->appendOutputTo(storage_path('logs/error-translator-harvest.log'));

Schedule::command('audit:cleanup')->dailyAt('02:00');
// Tamper-evident audit hash chain — async notary linking of audit_entries (flag-off by default).
if (config('audit.hash_chain.enabled', false)) {
    Schedule::command('audit:chain')->everyFiveMinutes()->withoutOverlapping(10)->onOneServer();
    Schedule::command('audit:verify-chain')->dailyAt('05:15')->withoutOverlapping(60)->onOneServer();
}
Schedule::command('agent-session-events:cleanup')->dailyAt('03:45')->withoutOverlapping(60)->onOneServer();
Schedule::command('memory:check-drift --notify')->dailyAt('04:15')->withoutOverlapping(60)->onOneServer();
// Cross-corpus contradiction scan — self-gates on memory.contradiction_scan.enabled (off by default).
Schedule::command('memory:detect-contradictions')->dailyAt('04:45')->withoutOverlapping(60)->onOneServer();
Schedule::command('worldmodel:rebuild')->dailyAt('02:15')->withoutOverlapping(60)->onOneServer();
Schedule::command('kg:build-communities')->dailyAt('02:45')->withoutOverlapping(60)->onOneServer();
Schedule::command('kg:merge-entities')->dailyAt('04:30')->withoutOverlapping(30)->onOneServer();
Schedule::command('signals:cleanup-bug-reports')->dailyAt('03:00');
Schedule::command('api-tokens:notify-expiring')->dailyAt('08:30')->withoutOverlapping(30)->onOneServer();
Schedule::command('sanctum:prune-expired --hours=48')->daily();
Schedule::command('tasks:recover-stuck')->everyFiveMinutes();
Schedule::command('websites:recover-stuck')->everyFiveMinutes();
Schedule::command('human-tasks:check-sla')->everyFiveMinutes();
Schedule::command('workflows:poll-time-gates')->everyMinute()->withoutOverlapping(1);
Schedule::command('secret-proxy:drain-audit')->everyMinute()->withoutOverlapping(1);

// Integration health checks, polling, token refresh, and Activepieces piece sync
Schedule::command('integrations:ping')->everyFifteenMinutes()->withoutOverlapping(10);
Schedule::command('integrations:poll')->everyFifteenMinutes()->withoutOverlapping(10);
Schedule::command('integrations:refresh-tokens')->everyFiveMinutes()->withoutOverlapping(3);
Schedule::command('integrations:sync-activepieces')->hourly()->withoutOverlapping(30);

// Refresh Reddit browser session tokens (token_v2 expires every ~24h)
Schedule::command('credentials:refresh-reddit')->hourly()->withoutOverlapping(5);

// Project scheduling & budget enforcement
Schedule::command('projects:check-budgets')->hourly();

// Upstream (platform-funded) credit runway alerts — emails the owner when low
Schedule::command('credits:check-upstream')->dailyAt('08:00')->withoutOverlapping(30);

// Relationship health scoring (daily)
Schedule::command('contacts:score-health')->dailyAt('03:30')->withoutOverlapping(60);

// Auto-skill generation from recurring experiment patterns (weekly)
Schedule::command('skills:auto-generate')->weeklyOn(0, '02:00')->withoutOverlapping(120);

// Agent memory consolidation & pruning (distil events BEFORE consolidate BEFORE prune)
Schedule::command('memory:distill-events')->dailyAt('01:30')->withoutOverlapping(60)->onOneServer();
Schedule::command('memories:consolidate')->dailyAt('02:30')->withoutOverlapping(90)->onOneServer();
Schedule::command('memories:prune')->dailyAt('03:00');
Schedule::command('memory:prune')->dailyAt('03:15')->withoutOverlapping(30);

// Agent feedback analysis — weekly batch generates EvolutionProposals for underperforming agents
Schedule::command('agents:analyze-feedback')->weeklyOn(1, '06:00');

// GEPA skill evolution cycle — generates and evaluates system_prompt mutations for mature skills
Schedule::command('skills:evolve')->weeklyOn(0, '03:00')->withoutOverlapping(120);

// Skill degradation monitor — hourly scan creates EvolutionProposals for underperforming skills
Schedule::command('skills:monitor-degradation')->hourly();

// Agentic AI Flywheel #5 — continuous production eval monitor (no-op unless EVAL_PRODUCTION_MONITOR=true)
Schedule::command('evaluation:monitor-production')->dailyAt('03:30')->withoutOverlapping(90)->onOneServer();

// Agentic AI Flywheel #4 — drift signals (no-op unless EVAL_DRIFT_MONITOR=true)
Schedule::command('evaluation:check-drift')->hourly()->withoutOverlapping(30)->onOneServer();

// Marketplace quality aggregation — roll up installed skill metrics into listing quality scores
Schedule::command('marketplace:aggregate-quality')->everySixHours();

// Prune growing tables: llm_request_logs (30d), semantic_cache_entries (expired+90d), assistant_messages (90d)
Schedule::command('model:prune')->dailyAt('04:00');

// failed_jobs was never pruned and had grown to 1916 rows on production (oldest
// 2026-04) — every row a resolved incident, drowning the recent ones that still
// matter. 30 days is long enough to investigate a failure after the fact.
Schedule::command('queue:prune-failed --hours=720')->dailyAt('04:15');

// Version update check
Schedule::command('system:check-updates')->hourly()->runInBackground();

// Pre-generate OpenAPI spec to storage/app/openapi/api.json so /docs/api.json is served from a static file
Schedule::command('scramble:export --path='.storage_path('app/openapi/api.json'))
    ->weeklyOn(1, '03:30')
    ->before(fn () => File::ensureDirectoryExists(storage_path('app/openapi')));

// Boruna Audit Console — nightly bundle integrity verification
if (config('boruna_audit.enabled', false)) {
    Schedule::command('boruna:verify --tenant=all --sample='.config('boruna_audit.verification.sample_size', 20))
        ->cron(config('boruna_audit.verification.schedule_cron', '0 3 * * *'))
        ->withoutOverlapping(120)
        ->runInBackground();
}

Schedule::command('conversations:expire')->everyFiveMinutes();

Schedule::job(new DispatchScheduledProjectsJob)->everyMinute();

// Provider ranker — aggregate 24h of llm_request_logs into per-(provider, model) median
// latency + cost-per-1k-tokens. Consumed by FallbackAiGateway when AiRequestDTO::gatewaySort is set.
Schedule::job(new ComputeProviderRankingJob)->everyFiveMinutes()->withoutOverlapping(4);

// Agent heartbeats — evaluate scheduled autonomous tasks every minute
Schedule::command('agents:heartbeats')->everyMinute()->withoutOverlapping(1);

// Clean stale per-agent serial execution locks
Schedule::command('agents:clean-locks')->everyFiveMinutes()->withoutOverlapping();

// Refresh webhooks with expiring TTLs (e.g. Jira Cloud 30-day webhook expiry)
Schedule::job(new RefreshExpiringWebhooksJob)->weekly();

// Sentry Watchdog — triage new Sentry issues for each enabled integration twice daily
Schedule::command('sentry:watchdog')
    ->twiceDaily(9, 18)
    ->withoutOverlapping(60);

// One digest per team for the runs above (the jobs take up to 10 min each on the experiments queue)
Schedule::command('sentry:watchdog-digest')
    ->twiceDailyAt(9, 18, 40)
    ->withoutOverlapping(30);

// Recover Sentry fix tasks whose external worker lease expired
Schedule::command('sentry-fix-tasks:reap')
    ->everyFifteenMinutes()
    ->withoutOverlapping(15);

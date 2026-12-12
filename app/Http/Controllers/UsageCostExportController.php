<?php

namespace App\Http\Controllers;

use App\Domain\Agent\Models\Agent;
use App\Domain\Shared\Models\Team;
use App\Infrastructure\AI\Models\LlmRequestLog;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Streams the current team's model calls (llm_request_logs) for a date range as CSV
 * with FinOps FOCUS columns. Restricted to team owners and admins.
 */
class UsageCostExportController extends Controller
{
    private const MAX_RANGE_DAYS = 366;

    private const FOCUS_HEADER = [
        'BilledCost', 'BillingCurrency', 'ChargeCategory', 'ChargeDescription',
        'ChargePeriodStart', 'ChargePeriodEnd', 'ConsumedQuantity', 'ConsumedUnit',
        'EffectiveCost', 'ListCost', 'ProviderName', 'PublisherName',
        'ResourceId', 'ResourceName', 'ServiceCategory', 'ServiceName', 'SubAccountId',
        'x_RequestId', 'x_Model', 'x_InputTokens', 'x_OutputTokens', 'x_KeySource',
        'x_ExperimentId', 'x_UserId',
    ];

    public function __invoke(Request $request): StreamedResponse
    {
        /** @var User $user */
        $user = $request->user();
        $teamId = app()->bound('currentTeam') ? app('currentTeam')->id : $user->current_team_id;
        $team = $teamId ? Team::find($teamId) : null;

        abort_unless($team instanceof Team && self::canExport($team, $user), 403);

        $validated = $request->validate([
            'from' => ['required', 'date_format:Y-m-d'],
            'to' => ['required', 'date_format:Y-m-d', 'after_or_equal:from'],
        ]);

        $fromDate = (string) $validated['from'];
        $toDate = (string) $validated['to'];
        $from = Carbon::createFromFormat('Y-m-d', $fromDate)->startOfDay();
        $toExclusive = Carbon::createFromFormat('Y-m-d', $toDate)->startOfDay()->addDay();

        if ($from->diffInDays($toExclusive) > self::MAX_RANGE_DAYS) {
            throw ValidationException::withMessages([
                'to' => 'The date range may not be longer than '.self::MAX_RANGE_DAYS.' days.',
            ]);
        }

        $query = LlmRequestLog::query()
            ->where('team_id', $team->id)
            ->where('created_at', '>=', $from)
            ->where('created_at', '<', $toExclusive)
            ->with('agent:id,name')
            ->orderBy('created_at')
            ->orderBy('id');

        $creditValueUsd = (float) config('llm_pricing.credit_value_usd', 0.001);
        $filename = 'usage-cost-'.$fromDate.'-to-'.$toDate.'.csv';

        return response()->streamDownload(function () use ($query, $creditValueUsd) {
            $out = fopen('php://output', 'w');
            if ($out === false) {
                return;
            }

            fputcsv($out, self::FOCUS_HEADER, ',', '"', '');

            foreach ($query->lazy(500) as $log) {
                fputcsv($out, array_map(self::escapeCell(...), self::row($log, $creditValueUsd)), ',', '"', '');
            }

            fclose($out);
        }, $filename, ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    public static function canExport(Team $team, User $user): bool
    {
        if ($team->owner_id === $user->id) {
            return true;
        }

        return $team->users()
            ->where('users.id', $user->id)
            ->wherePivotIn('role', ['owner', 'admin'])
            ->exists();
    }

    /**
     * @return list<mixed>
     */
    private static function row(LlmRequestLog $log, float $creditValueUsd): array
    {
        $cost = round(((int) $log->cost_credits) * $creditValueUsd, 6);
        $createdAt = $log->getAttribute('created_at');
        $completedAt = $log->getAttribute('completed_at');
        $start = $createdAt instanceof \DateTimeInterface ? $createdAt->format(DATE_ATOM) : $createdAt;
        $end = $completedAt instanceof \DateTimeInterface ? $completedAt->format(DATE_ATOM) : $start;
        $agent = $log->agent;
        $provider = (string) $log->provider;
        $model = (string) $log->model;

        return [
            $cost,
            'USD',
            'Usage',
            $provider.'/'.$model.' model call',
            $start,
            $end,
            (int) $log->input_tokens + (int) $log->output_tokens,
            'Tokens',
            $cost,
            $cost,
            $provider,
            $provider,
            $log->agent_id,
            $agent instanceof Agent ? $agent->name : null,
            'AI and Machine Learning',
            'FleetQ',
            $log->getAttribute('team_id'),
            $log->id,
            $model,
            (int) $log->input_tokens,
            (int) $log->output_tokens,
            $log->byok_source,
            $log->experiment_id,
            $log->user_id,
        ];
    }

    /**
     * Neutralise spreadsheet formula injection: prefix cells starting with = + - @ with an apostrophe.
     */
    private static function escapeCell(mixed $value): mixed
    {
        if (is_string($value) && $value !== '' && in_array($value[0], ['=', '+', '-', '@'], true)) {
            return "'".$value;
        }

        return $value;
    }
}

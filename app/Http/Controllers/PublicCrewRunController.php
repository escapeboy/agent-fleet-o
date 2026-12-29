<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Domain\Crew\Actions\BuildCrewRunReportAction;
use App\Domain\Crew\Models\CrewExecution;
use App\Domain\Crew\Support\SharedCrewRunPresenter;
use App\Domain\Shared\Scopes\TeamScope;
use Illuminate\Http\Response;

/**
 * The public read-only report of one shared crew run. No sign-in: the token in
 * the URL is the permission.
 */
class PublicCrewRunController extends Controller
{
    public function show(
        string $shareToken,
        BuildCrewRunReportAction $builder,
        SharedCrewRunPresenter $presenter,
    ): Response {
        $run = CrewExecution::withoutGlobalScopes()
            ->where('share_token', $shareToken)
            ->where('share_expires_at', '>', now())
            // Keeps the soft-delete scope, so a deleted crew takes its links with it.
            ->whereHas('crew', fn ($query) => $query->withoutGlobalScope(TeamScope::class))
            ->first();

        abort_if($run === null, 404, 'This link is not available.');

        $report = $presenter->present(
            $builder->execute($run, withApprovals: false),
            $run->getAttribute('share_config'),
        );

        return response()
            ->view('public.crew-run', ['report' => $report])
            ->header('Cache-Control', 'no-store, private');
    }
}

<?php

namespace App\Http\Controllers;

use App\Domain\Experiment\Models\Experiment;
use App\Domain\Experiment\Services\SharedExperimentPresenter;
use Illuminate\Http\RedirectResponse;
use Illuminate\View\View;

class PublicExperimentController extends Controller
{
    public function show(string $shareToken, SharedExperimentPresenter $presenter): View|RedirectResponse
    {
        $experiment = Experiment::withoutGlobalScopes()
            ->where('share_token', $shareToken)
            ->where('share_enabled', true)
            ->firstOrFail();

        if ($experiment->isShareExpired()) {
            abort(404, 'This share link has expired.');
        }

        $config = array_merge([
            'show_costs' => false,
            'show_stages' => true,
            'show_outputs' => true,
            'show_deliverables' => false,
            'expires_at' => null,
        ], $experiment->share_config ?? []);

        $stages = collect();
        if ($config['show_stages']) {
            // The relation stays bound to this experiment; a signed-in viewer of
            // another team must see the same page as a guest.
            $stages = $experiment->stages()
                ->withoutGlobalScopes()
                ->orderBy('iteration')
                ->get(['id', 'stage', 'status', 'started_at', 'completed_at', 'output_snapshot']);
        }

        $stageResults = $stages->mapWithKeys(
            fn ($stage) => [$stage->getKey() => $presenter->stageResult($stage, $config)],
        );
        $deliverables = $config['show_deliverables'] ? $presenter->deliverables($experiment) : [];

        // Hide sensitive internal JSONB fields before passing to the unauthenticated view
        $experiment->setHidden([
            'constraints', 'orchestration_config', 'success_criteria',
            'share_token', 'share_config', 'input_data', 'playbook_config',
        ]);

        return view('public.experiment', compact('experiment', 'config', 'stages', 'stageResults', 'deliverables'));
    }
}

<?php

namespace App\Livewire\Metrics;

use App\Domain\Metrics\Services\RocsCalculator;
use App\Http\Controllers\UsageCostExportController;
use Livewire\Component;

class RocsPage extends Component
{
    public string $timeWindow = '30d';

    public function updatedTimeWindow(): void
    {
        // Triggers re-render
    }

    public function render(RocsCalculator $calculator)
    {
        $cutoff = match ($this->timeWindow) {
            '24h' => now()->subDay(),
            '7d' => now()->subWeek(),
            '30d' => now()->subMonth(),
            '90d' => now()->subMonths(3),
            default => now()->subMonth(),
        };

        $user = auth()->user();
        $team = $user->currentTeam;
        $report = $calculator->forTeam($team->id, $cutoff);

        return view('livewire.metrics.rocs-page', [
            'summary' => $report['summary'],
            'byExperiment' => $report['by_experiment'],
            'byAgent' => $report['by_agent'],
            'canExportUsage' => UsageCostExportController::canExport($team, $user),
            'exportFrom' => $cutoff->format('Y-m-d'),
            'exportTo' => now()->format('Y-m-d'),
        ])->layout('layouts.app', ['header' => 'Return on Cognitive Spend']);
    }
}

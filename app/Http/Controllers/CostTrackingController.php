<?php

namespace App\Http\Controllers;

use App\Support\ExportDatasetBuilder;
use App\Support\ExportFilter;
use App\Support\ProjectCostCalculator;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class CostTrackingController extends Controller
{
    public function index(Request $request): Response
    {
        $filters = ExportFilter::fromRequest($request);
        $dataset = ExportDatasetBuilder::build('costs', $filters);
        $projects = $dataset['rows'];

        // All summary amounts are net (fara TVA), like the rows they add up.
        $summary = [
            'projects_count' => $projects->count(),
            'budget_total' => (float) $projects->sum(fn (array $row) => (float) ($row['budget'] ?? 0)),
            'quotes_total' => (float) $projects->sum(fn (array $row) => (float) ($row['total_net'] ?? 0)),
            'accepted_total' => (float) $projects->sum(fn (array $row) => (float) ($row['accepted_total_net'] ?? 0)),
            'actual_total' => round((float) $projects->sum(fn (array $row) => (float) ($row['actual_total'] ?? 0)), 2),
            'over_budget_count' => $projects->where('budget_status', ProjectCostCalculator::HEALTH_OVER_BUDGET)->count(),
            'at_risk_count' => $projects->where('budget_status', ProjectCostCalculator::HEALTH_AT_RISK)->count(),
            'missing_costs_count' => $projects->where('budget_status', ProjectCostCalculator::HEALTH_MISSING_COSTS)->count(),
            'at_risk_tolerance_pts' => ProjectCostCalculator::AT_RISK_TOLERANCE_PTS,
            'missing_costs_gap_pts' => ProjectCostCalculator::MISSING_COSTS_GAP_PTS,
        ];

        return Inertia::render('CostTracking/Index', [
            'projects' => $projects,
            'filters' => $filters,
            'summary' => $summary,
        ]);
    }
}

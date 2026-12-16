<?php

namespace App\Http\Controllers;

use App\Models\CostEntry;
use App\Models\Document;
use App\Models\MaterialInvoice;
use App\Models\Project;
use App\Support\CostControlCenter;
use App\Support\ExportDatasetBuilder;
use App\Support\ExportFilter;
use App\Support\ProjectCostCalculator;
use Illuminate\Http\RedirectResponse;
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
            // Where no forecast can be made, the cost so far stands in for it.
            'forecast_total' => round((float) $projects->sum(fn (array $row) => (float) ($row['forecast_total'] ?? $row['actual_total'] ?? 0)), 2),
            'at_risk_tolerance_pts' => ProjectCostCalculator::AT_RISK_TOLERANCE_PTS,
            'forecast_pace_min_progress' => ProjectCostCalculator::FORECAST_PACE_MIN_PROGRESS,
            'missing_costs_gap_pts' => ProjectCostCalculator::MISSING_COSTS_GAP_PTS,
            'euro' => \App\Support\EuroCost::total(array_values(\App\Support\EuroCost::forProjects(
                Project::query()->whereIn('id', $projects->pluck('project_id'))->get()
            ))),
        ];

        return Inertia::render('CostTracking/Index', [
            'projects' => $projects,
            'filters' => $filters,
            'summary' => $summary,
        ]);
    }

    /**
     * Cost Control Center of one project: sold, budget and actual per phase,
     * with the cost entries behind every figure.
     */
    public function show(Request $request, Project $project): Response
    {
        $this->authorize('view', $project);

        $project->loadMissing('client:id,name');

        return Inertia::render('CostTracking/Show', CostControlCenter::forProject($project) + [
            'project' => [
                'id' => $project->id,
                'name' => $project->name,
                'status' => $project->status,
                'client' => $project->client?->name,
            ],
            'permits' => $this->permits($project),
            'euro' => \App\Support\EuroCost::forProject($project),
            'contracts' => \App\Support\ContractorOffers::forProject($project),
            'phaseOptions' => $project->phases()->reorder()->orderBy('order')->orderBy('id')->get(['id', 'name'])->map(fn ($phase) => ['id' => $phase->id, 'name' => $phase->name])->values(),
            'canEdit' => $request->user()->can('update', $project),
            'entriesLimit' => CostControlCenter::ENTRIES_LIMIT,
            'categoryLabels' => \App\Models\ProjectBudgetLine::$categoryLabels,
            'atRiskTolerancePts' => ProjectCostCalculator::AT_RISK_TOLERANCE_PTS,
            // Keys of the site this project belongs to, for splitting its costs.
            'allocationKeys' => $project->project_group_id
                ? \App\Models\AllocationKey::query()->where('project_group_id', $project->project_group_id)->orderBy('name')->get(['id', 'name'])
                : [],
            'group' => $project->project_group_id ? \App\Models\ProjectGroup::query()->find($project->project_group_id, ['id', 'name']) : null,
        ]);
    }

    /**
     * Moves the invoice or document behind a cost entry to a phase. The
     * observers rewrite the ledger entry.
     */
    public function assignPhase(Request $request, Project $project, CostEntry $entry): RedirectResponse
    {
        $this->authorize('update', $project);
        abort_unless((int) $entry->project_id === (int) $project->id, 404);

        $data = $request->validate([
            'phase_id' => ['nullable', 'integer'],
        ]);

        $phaseId = $data['phase_id'] ?? null;
        if ($phaseId !== null) {
            abort_unless($project->phases()->whereKey($phaseId)->exists(), 422, 'Etapa nu apartine proiectului.');
        }

        $source = $entry->source;

        // A split cost: all its shares go on Documentation, or on no phase.
        if ((int) $entry->split_no > 0 && $source) {
            $isDocumentation = $phaseId !== null && $project->phases()->whereKey($phaseId)->where('kind', \App\Models\ProjectPhase::KIND_DOCUMENTATION)->exists();
            if ($phaseId !== null && ! $isDocumentation) {
                return back()->with('error', 'Un cost impartit pe hale poate sta doar pe etapa Documentatie si autorizare (pe fiecare hala) sau fara etapa.');
            }

            \App\Support\CostAllocator::setPhaseKind($source, $isDocumentation ? \App\Models\ProjectPhase::KIND_DOCUMENTATION : null);

            return back()->with('success', $isDocumentation ? 'Cota fiecarei hale este acum pe etapa Documentatie si autorizare.' : 'Costul impartit nu mai este pe nicio etapa.');
        }

        if ($source instanceof \App\Models\Expense) {
            $source->update(['phase_id' => $phaseId]);

            return back()->with('success', 'Costul a fost mutat pe etapa aleasa.');
        }

        if ($source instanceof MaterialInvoice) {
            $source->update(['phase_id' => $phaseId]);
        } elseif ($source instanceof Document) {
            $source->update(['stage_id' => $phaseId]);
        } else {
            return back()->with('error', 'Costul acesta urmeaza etapa planificarii de personal si nu se muta de aici.');
        }

        return back()->with('success', 'Costul a fost mutat pe etapa aleasa.');
    }

    /**
     * Papers before work starts: the project's list, or its site's.
     */
    private function permits(Project $project): ?array
    {
        ['items' => $items, 'group' => $group] = \App\Support\PermitChecklist::forProject($project);
        $summary = \App\Support\PermitChecklist::summary($items);

        return [
            'summary' => $summary,
            'url' => $group ? route('permits.group', $group) : route('permits.project', $project),
            'scope' => $group ? 'santierul ' . $group->name : null,
        ];
    }
}

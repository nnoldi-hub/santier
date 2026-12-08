<?php

namespace App\Http\Controllers;

use App\Models\Contractor;
use App\Models\Project;
use App\Models\ProjectBudget;
use App\Models\ProjectBudgetLine;
use App\Models\ProjectPhase;
use App\Models\Quote;
use App\Models\SiteContractorPlan;
use App\Support\ProjectBudgetBuilder;
use App\Support\ProjectCostCalculator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Proiect > Buget pe etape: the cost budget per phase and category, next to
 * the actual cost recorded so far.
 */
class ProjectBudgetController extends Controller
{
    public function show(Request $request, Project $project): Response
    {
        $this->authorize('view', $project);

        $budget = ProjectCostCalculator::activeBudget($project);
        $budget?->load(['lines.phase:id,name', 'quote:id,title,version', 'creator:id,name']);

        $phases = $project->phases()->orderBy('order')->orderBy('id')->get(['id', 'name', 'progress_pct']);

        $acceptedQuote = Quote::query()
            ->where('project_id', $project->id)
            ->where('status', 'accepted')
            ->latest('accepted_at')
            ->latest('id')
            ->first(['id', 'title', 'version', 'total_net']);

        return Inertia::render('Projects/Budget', [
            'project' => $project->only(['id', 'name', 'total_budget']),
            'budget' => $budget ? [
                'id' => $budget->id,
                'version' => $budget->version,
                'source_label' => ProjectBudget::$sourceLabels[$budget->source] ?? $budget->source,
                'quote' => $budget->quote ? ['id' => $budget->quote->id, 'title' => $budget->quote->title, 'version' => $budget->quote->version] : null,
                'created_at' => optional($budget->created_at)->format('Y-m-d H:i'),
                'creator' => $budget->creator?->name,
                'total' => $budget->total(),
            ] : null,
            'phases' => $this->phaseRows($project, $phases, $budget),
            'unassigned' => $budget ? $this->unassignedRows($budget) : [],
            'versions' => ProjectBudget::query()
                ->where('project_id', $project->id)
                ->orderByDesc('version')
                ->get(['id', 'version', 'source', 'is_active', 'created_at'])
                ->map(fn (ProjectBudget $version) => [
                    'id' => $version->id,
                    'version' => $version->version,
                    'source_label' => ProjectBudget::$sourceLabels[$version->source] ?? $version->source,
                    'is_active' => $version->is_active,
                    'created_at' => optional($version->created_at)->format('Y-m-d'),
                    'total' => $version->total(),
                ]),
            'acceptedQuote' => $acceptedQuote,
            'subcontractors' => ProjectCostCalculator::subcontractorContracts($project),
            'contractNearLimitPct' => ProjectCostCalculator::CONTRACT_NEAR_LIMIT_PCT,
            'categoryOptions' => collect(ProjectBudgetLine::$categoryLabels)
                ->map(fn ($label, $value) => ['value' => $value, 'label' => $label])
                ->values(),
            'canEdit' => $request->user()->can('update', $project),
        ]);
    }

    public function generateFromQuote(Request $request, Project $project): RedirectResponse
    {
        $this->authorize('update', $project);

        $quote = Quote::query()
            ->where('project_id', $project->id)
            ->where('status', 'accepted')
            ->latest('accepted_at')
            ->latest('id')
            ->first();

        if (! $quote) {
            return back()->with('error', 'Proiectul nu are o oferta acceptata.');
        }

        $budget = ProjectBudgetBuilder::fromQuote($quote, $request->user()->id);

        if (! $budget) {
            return back()->with('error', 'Oferta acceptata nu are preturi de cost pe linii, deci nu se poate genera bugetul.');
        }

        return back()->with('success', 'Bugetul v' . $budget->version . ' a fost generat din oferta acceptata.');
    }

    public function storeLine(Request $request, Project $project): RedirectResponse
    {
        $this->authorize('update', $project);

        $data = $this->validateLine($request, $project);
        $budget = ProjectCostCalculator::activeBudget($project) ?? $this->createManualBudget($request, $project);

        $budget->lines()->create([
            'tenant_id' => $project->tenant_id,
            'phase_id' => $data['phase_id'] ?? null,
            'category' => $data['category'],
            'description' => $data['description'] ?? null,
            'amount' => $data['amount'],
        ]);

        return back()->with('success', 'Linia de buget a fost adaugata.');
    }

    public function updateLine(Request $request, Project $project, ProjectBudgetLine $line): RedirectResponse
    {
        $this->authorize('update', $project);
        $this->ensureLineBelongsToActiveBudget($project, $line);

        $line->update($this->validateLine($request, $project));

        return back()->with('success', 'Linia de buget a fost actualizata.');
    }

    public function destroyLine(Project $project, ProjectBudgetLine $line): RedirectResponse
    {
        $this->authorize('update', $project);
        $this->ensureLineBelongsToActiveBudget($project, $line);

        $line->delete();

        return back()->with('success', 'Linia de buget a fost stearsa.');
    }

    public function activateVersion(Project $project, ProjectBudget $budget): RedirectResponse
    {
        $this->authorize('update', $project);
        abort_unless((int) $budget->project_id === (int) $project->id, 404);

        ProjectBudget::query()
            ->where('project_id', $project->id)
            ->where('is_active', true)
            ->where('id', '!=', $budget->id)
            ->get()
            ->each(fn (ProjectBudget $other) => $other->update(['is_active' => false]));

        $budget->update(['is_active' => true]);

        return back()->with('success', 'Bugetul v' . $budget->version . ' este acum activ.');
    }

    /**
     * Sets the contracted value of a subcontractor. Allowed even after the
     * site organisation plan is approved and locked: contracts are often
     * signed after planning, and this field does not change the plan itself.
     * When the contractor has several plans on the project, the value is
     * kept on the first one and cleared on the others, so it is not counted twice.
     */
    public function updateContractValue(Request $request, Project $project, int $contractor): RedirectResponse
    {
        $this->authorize('update', $project);

        $data = $request->validate([
            'contract_value' => ['nullable', 'numeric', 'min:0', 'max:999999999.99'],
        ]);

        // The contractor must belong to the project's tenant.
        Contractor::query()->where('tenant_id', $project->tenant_id)->findOrFail($contractor);

        $plans = SiteContractorPlan::query()
            ->where('project_id', $project->id)
            ->where('contractor_id', $contractor)
            ->orderBy('id')
            ->get();

        if ($plans->isEmpty()) {
            $plans = collect([SiteContractorPlan::create([
                'tenant_id' => $project->tenant_id,
                'project_id' => $project->id,
                'contractor_id' => $contractor,
                'contract_status' => 'signed',
                'availability_status' => 'ok',
            ])]);
        }

        $plans->first()->update(['contract_value' => $data['contract_value'] ?? null]);
        $plans->slice(1)->each(fn (SiteContractorPlan $plan) => $plan->update(['contract_value' => null]));

        return back()->with('success', 'Valoarea contractata a fost salvata.');
    }

    private function phaseRows(Project $project, $phases, ?ProjectBudget $budget): array
    {
        $lines = $budget ? $budget->lines : collect();

        return $phases->map(function (ProjectPhase $phase) use ($project, $lines) {
            $phaseLines = $lines->where('phase_id', $phase->id);
            $actual = ProjectCostCalculator::actualCosts($project, (int) $phase->id);
            $budgetTotal = round((float) $phaseLines->sum('amount'), 2);

            $categories = collect(ProjectBudgetLine::$categoryLabels)->map(function ($label, $category) use ($phaseLines, $actual) {
                $categoryLines = $phaseLines->where('category', $category);

                return [
                    'category' => $category,
                    'label' => $label,
                    'budget' => round((float) $categoryLines->sum('amount'), 2),
                    'actual' => $this->actualForCategory($category, $actual),
                    'lines' => $categoryLines->map(fn (ProjectBudgetLine $line) => [
                        'id' => $line->id,
                        'category' => $line->category,
                        'description' => $line->description,
                        'amount' => (float) $line->amount,
                        'phase_id' => $line->phase_id,
                    ])->values(),
                ];
            })->filter(fn ($row) => $row['budget'] > 0 || ($row['actual'] ?? 0) > 0 || $row['lines']->isNotEmpty())->values();

            return [
                'id' => $phase->id,
                'name' => $phase->name,
                'progress_pct' => (int) $phase->progress_pct,
                'budget' => $budgetTotal,
                'actual' => $actual['total'],
                'consumed_pct' => $budgetTotal > 0 ? round($actual['total'] / $budgetTotal * 100, 1) : null,
                'categories' => $categories,
            ];
        })->values()->all();
    }

    private function unassignedRows(ProjectBudget $budget): array
    {
        return $budget->lines
            ->whereNull('phase_id')
            ->map(fn (ProjectBudgetLine $line) => [
                'id' => $line->id,
                'stage_name' => $line->stage_name,
                'category' => $line->category,
                'category_label' => ProjectBudgetLine::$categoryLabels[$line->category] ?? $line->category,
                'description' => $line->description,
                'amount' => (float) $line->amount,
            ])
            ->values()
            ->all();
    }

    /**
     * Actual cost recorded for a category. Equipment and other costs have no
     * actual source yet (the app stores equipment reservations, not hours).
     */
    private function actualForCategory(string $category, array $actual): ?float
    {
        return match ($category) {
            ProjectBudgetLine::CATEGORY_MATERIALS => $actual['materials'],
            ProjectBudgetLine::CATEGORY_LABOR => $actual['labor'],
            ProjectBudgetLine::CATEGORY_SUBCONTRACTORS => $actual['subcontractors'],
            default => null,
        };
    }

    private function validateLine(Request $request, Project $project): array
    {
        return $request->validate([
            'phase_id' => ['nullable', 'integer', Rule::exists('project_phases', 'id')->where('project_id', $project->id)],
            'category' => ['required', Rule::in(array_keys(ProjectBudgetLine::$categoryLabels))],
            'description' => ['nullable', 'string', 'max:255'],
            'amount' => ['required', 'numeric', 'min:0', 'max:999999999.99'],
        ]);
    }

    private function createManualBudget(Request $request, Project $project): ProjectBudget
    {
        return ProjectBudget::create([
            'tenant_id' => $project->tenant_id,
            'project_id' => $project->id,
            'version' => (int) ProjectBudget::query()->where('project_id', $project->id)->max('version') + 1,
            'source' => ProjectBudget::SOURCE_MANUAL,
            'is_active' => true,
            'created_by' => $request->user()->id,
        ]);
    }

    /**
     * Only the active version is editable: archived versions are a record
     * of what the budget used to be.
     */
    private function ensureLineBelongsToActiveBudget(Project $project, ProjectBudgetLine $line): void
    {
        $line->loadMissing('budget');

        abort_unless(
            $line->budget
            && (int) $line->budget->project_id === (int) $project->id
            && $line->budget->is_active,
            404
        );
    }
}

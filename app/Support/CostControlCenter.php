<?php

namespace App\Support;

use App\Models\CostEntry;
use App\Models\Document;
use App\Models\MaterialInvoice;
use App\Models\Project;
use App\Models\ProjectBudgetLine;
use App\Models\ProjectPhase;
use App\Models\Quote;
use App\Models\SiteStaffTimeEntry;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * Cost Control Center for one project: for every phase, what was sold
 * (accepted quotes), what the cost budget allows and what was actually spent
 * (cost ledger), with the entries behind each figure.
 *
 * All amounts are net (fara TVA).
 */
class CostControlCenter
{
    /** Ledger entries sent to the page for the drill-down. */
    public const ENTRIES_LIMIT = 500;

    public const MONTHS = 12;

    /** Key used for costs and quote lines without a phase. */
    public const UNASSIGNED = 'none';

    public static function forProject(Project $project): array
    {
        $phases = $project->phases()->reorder()->orderBy('order')->orderBy('id')->get(['id', 'name', 'progress_pct', 'status', 'order']);
        $activeBudget = ProjectCostCalculator::activeBudget($project);
        $budgetLines = $activeBudget ? $activeBudget->lines()->get(['phase_id', 'category', 'amount']) : collect();

        $entries = CostEntry::query()
            ->where('tenant_id', $project->tenant_id)
            ->where('project_id', $project->id)
            ->orderByDesc('incurred_on')
            ->orderByDesc('id')
            ->get(['id', 'phase_id', 'category', 'source_type', 'source_id', 'split_no', 'amount_net', 'incurred_on', 'description']);

        $quotes = self::acceptedQuotes($project);
        $sold = self::soldByPhase($quotes, $phases);

        $phaseRows = $phases->map(function (ProjectPhase $phase) use ($project, $entries, $sold) {
            $phaseEntries = $entries->where('phase_id', $phase->id);
            $budget = ProjectCostCalculator::phaseBudget($project, $phase);
            $actual = round((float) $phaseEntries->sum('amount_net'), 2);

            return self::row(
                key: (string) $phase->id,
                name: $phase->name,
                sold: $sold[$phase->id] ?? null,
                budget: $budget['source'] === ProjectCostCalculator::BUDGET_SOURCE_NONE ? null : $budget['amount'],
                budgetSourceLabel: $budget['source_label'],
                actual: $actual,
                byCategory: self::sumByCategory($phaseEntries),
                progress: (int) $phase->progress_pct,
            );
        })->values();

        $unassignedEntries = $entries->whereNull('phase_id');
        $unassigned = null;
        if ($unassignedEntries->isNotEmpty() || isset($sold[self::UNASSIGNED])) {
            $unassignedBudget = $budgetLines->whereNull('phase_id')->sum('amount');
            $unassigned = self::row(
                key: self::UNASSIGNED,
                name: 'Fara etapa',
                sold: $sold[self::UNASSIGNED] ?? null,
                budget: $unassignedBudget > 0 ? round((float) $unassignedBudget, 2) : null,
                budgetSourceLabel: null,
                actual: round((float) $unassignedEntries->sum('amount_net'), 2),
                byCategory: self::sumByCategory($unassignedEntries),
                progress: null,
            );
        }

        $budgetInfo = ProjectCostCalculator::projectBudget($project);
        $actualTotal = round((float) $entries->sum('amount_net'), 2);
        $progress = ProjectCostCalculator::progressPct($project);
        $soldTotal = $quotes->isEmpty() ? null : round((float) $quotes->sum('total_net'), 2);
        $health = ProjectCostCalculator::budgetHealth($budgetInfo['amount'], $actualTotal, $progress, ProjectCostCalculator::phasesForecast($project, $actualTotal));

        return [
            'summary' => [
                'sold' => $soldTotal,
                'budget' => $budgetInfo['amount'],
                'budget_source_label' => $budgetInfo['source_label'],
                'actual' => $actualTotal,
                'margin' => $soldTotal !== null ? round($soldTotal - $actualTotal, 2) : null,
                'planned_margin' => ($soldTotal !== null && $budgetInfo['amount'] !== null) ? round($soldTotal - $budgetInfo['amount'], 2) : null,
                'progress_pct' => $progress,
                'consumed_pct' => ($budgetInfo['amount'] ?? 0) > 0 ? round($actualTotal / $budgetInfo['amount'] * 100, 1) : null,
                'status' => $health['status'],
                'status_label' => $health['status_label'],
                'forecast' => $health['forecast'],
                'forecast_label' => $health['forecast_label'],
                'forecast_vs_budget' => $health['forecast_vs_budget'],
                'forecast_margin' => ($soldTotal !== null && $health['forecast'] !== null) ? round($soldTotal - $health['forecast'], 2) : null,
                'unassigned_actual' => $unassigned['actual'] ?? 0.0,
            ],
            'phases' => $phaseRows->all(),
            'unassigned' => $unassigned,
            'categories' => self::categoryRows($budgetLines, $entries, (bool) $activeBudget),
            'months' => self::monthly($entries),
            'entries' => $entries->take(self::ENTRIES_LIMIT)->map(fn (CostEntry $entry) => self::entryRow($entry))->values()->all(),
            'entriesTotal' => $entries->count(),
            'subcontractors' => ProjectCostCalculator::subcontractorContracts($project),
            'hasActiveBudget' => (bool) $activeBudget,
            'stock' => SiteStock::summary($project),
        ];
    }

    private static function row(string $key, string $name, ?float $sold, ?float $budget, ?string $budgetSourceLabel, float $actual, array $byCategory, ?int $progress): array
    {
        $health = ProjectCostCalculator::budgetHealth($budget, $actual, $progress);

        return [
            'key' => $key,
            'name' => $name,
            'progress_pct' => $progress,
            'sold' => $sold,
            'budget' => $budget,
            'budget_source_label' => $budgetSourceLabel,
            'actual' => $actual,
            'actual_by_category' => $byCategory,
            'remaining' => $budget !== null ? round($budget - $actual, 2) : null,
            'consumed_pct' => ($budget ?? 0) > 0 ? round($actual / $budget * 100, 1) : null,
            'margin' => $sold !== null ? round($sold - $actual, 2) : null,
            'status' => $health['status'],
            'status_label' => $health['status_label'],
            'forecast' => $health['forecast'],
            'forecast_label' => $health['forecast_label'],
            'forecast_vs_budget' => $health['forecast_vs_budget'],
        ];
    }

    /**
     * Sold value per phase: the sell totals of the accepted quotes' lines,
     * matched to phases by stage name, scaled so each quote adds up to its
     * net total (discounts included).
     *
     * @return array<int|string, float>
     */
    private static function soldByPhase(Collection $quotes, Collection $phases): array
    {
        $byName = [];
        foreach ($phases as $phase) {
            $byName[self::normalizeName($phase->name)] ??= $phase->id;
        }

        $result = [];
        foreach ($quotes as $quote) {
            $linesTotal = (float) $quote->items->sum('line_sell_total');
            if ($linesTotal <= 0) {
                continue;
            }

            $scale = (float) $quote->total_net > 0 ? (float) $quote->total_net / $linesTotal : 1.0;

            foreach ($quote->items as $item) {
                $key = $byName[self::normalizeName((string) ($item->stage_name ?? ''))] ?? self::UNASSIGNED;
                $result[$key] = ($result[$key] ?? 0) + (float) $item->line_sell_total * $scale;
            }
        }

        return array_map(fn ($value) => round($value, 2), $result);
    }

    private static function acceptedQuotes(Project $project): Collection
    {
        return Quote::query()
            ->where('tenant_id', $project->tenant_id)
            ->where('project_id', $project->id)
            ->where('status', 'accepted')
            ->with('items:id,quote_id,stage_name,line_sell_total')
            ->get(['id', 'total_net']);
    }

    /**
     * @return array<string, float>
     */
    private static function sumByCategory(Collection $entries): array
    {
        return $entries->groupBy('category')
            ->map(fn (Collection $group) => round((float) $group->sum('amount_net'), 2))
            ->all();
    }

    private static function categoryRows(Collection $budgetLines, Collection $entries, bool $hasBudget): array
    {
        $actual = self::sumByCategory($entries);

        return collect(ProjectBudgetLine::$categoryLabels)
            ->map(function (string $label, string $category) use ($budgetLines, $actual, $hasBudget) {
                $budget = $hasBudget ? round((float) $budgetLines->where('category', $category)->sum('amount'), 2) : null;
                $spent = $actual[$category] ?? 0.0;

                return [
                    'category' => $category,
                    'label' => $label,
                    'budget' => $budget,
                    'actual' => $spent,
                    'consumed_pct' => ($budget ?? 0) > 0 ? round($spent / $budget * 100, 1) : null,
                    'tracked' => true,
                ];
            })
            ->filter(fn (array $row) => ($row['budget'] ?? 0) > 0 || $row['actual'] > 0)
            ->values()
            ->all();
    }

    /**
     * Actual cost per month for the last MONTHS months, with the running total.
     */
    private static function monthly(Collection $entries): array
    {
        $start = now()->startOfMonth()->subMonths(self::MONTHS - 1);
        $before = (float) $entries->filter(fn (CostEntry $entry) => $entry->incurred_on && Carbon::parse($entry->incurred_on)->lt($start))->sum('amount_net');
        $byMonth = $entries
            ->filter(fn (CostEntry $entry) => $entry->incurred_on && Carbon::parse($entry->incurred_on)->gte($start))
            ->groupBy(fn (CostEntry $entry) => Carbon::parse($entry->incurred_on)->format('Y-m'))
            ->map(fn (Collection $group) => (float) $group->sum('amount_net'));

        $running = $before;
        $months = [];
        for ($month = $start->copy(); $month->lte(now()); $month->addMonth()) {
            $amount = round($byMonth[$month->format('Y-m')] ?? 0, 2);
            $running += $amount;
            $months[] = [
                'month' => $month->format('Y-m'),
                'amount' => $amount,
                'cumulative' => round($running, 2),
            ];
        }

        return $months;
    }

    private static function entryRow(CostEntry $entry): array
    {
        [$sourceLabel, $url, $assignable] = match ($entry->source_type) {
            (new MaterialInvoice())->getMorphClass() => [MaterialInvoice::$costCategoryDocumentLabels[$entry->category] ?? 'Factura materiale', route('material-invoices.edit', $entry->source_id), true],
            (new Document())->getMorphClass() => ['Document subcontractor', route('documents.edit', $entry->source_id), true],
            (new \App\Models\Expense())->getMorphClass() => ['Cheltuiala', route('expenses.index'), false],
            (new SiteStaffTimeEntry())->getMorphClass() => ['Pontaj', null, false],
            (new \App\Models\SiteStockMovement())->getMorphClass() => ['Transfer de material', null, false],
            default => ['Cost', null, false],
        };

        $sourceKey = match ($entry->source_type) {
            (new MaterialInvoice())->getMorphClass() => 'material_invoice',
            (new Document())->getMorphClass() => 'document',
            (new \App\Models\Expense())->getMorphClass() => 'expense',
            default => null,
        };

        return [
            'id' => $entry->id,
            'phase_key' => $entry->phase_id ? (string) $entry->phase_id : self::UNASSIGNED,
            'category' => $entry->category,
            'date' => $entry->incurred_on ? Carbon::parse($entry->incurred_on)->format('Y-m-d') : null,
            'description' => $entry->description,
            'amount' => (float) $entry->amount_net,
            'source_label' => $sourceLabel,
            'url' => $url,
            // Invoices and documents can be moved to a phase from here; a
            // timesheet entry follows the phase of its staff plan. A cost
            // split between projects has no phase.
            'assignable' => $assignable && (int) $entry->split_no === 0,
            'source_key' => $sourceKey,
            'source_id' => (int) $entry->source_id,
            'split' => (int) $entry->split_no > 0,
        ];
    }

    private static function normalizeName(string $value): string
    {
        return mb_strtolower(trim(preg_replace('/\s+/u', ' ', $value) ?? ''));
    }
}

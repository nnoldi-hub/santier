<?php

namespace App\Support;

use App\Models\CostEntry;
use App\Models\Document;
use App\Models\MaterialInvoice;
use App\Models\Project;
use App\Models\ProjectBudget;
use App\Models\ProjectPhase;
use App\Models\Quote;
use App\Models\SiteBudgetPlan;
use App\Models\SiteContractorPlan;
use App\Models\SiteEquipmentPlan;
use App\Models\SiteMaterialPlan;
use App\Models\SiteStaffPlan;
use App\Models\SiteStaffTimeEntry;

/**
 * Single source of truth for project cost figures.
 *
 * Every amount returned here is NET (fara TVA), so budget, quotes and actual
 * costs can be compared directly. Before this class, the cost screens mixed
 * gross invoice totals with net quotes/plans and summed every document type
 * (contracts and offers included) as spent money.
 */
class ProjectCostCalculator
{
    /**
     * Document types that represent money actually owed/spent. Contracts,
     * offers, estimates, delivery notes and the rest carry an amount for
     * reference only and must never be counted as cost.
     */
    public const COST_DOCUMENT_TYPES = ['invoice', 'resource_invoice'];

    public const BUDGET_SOURCE_PROJECT_BUDGET = 'project_budget';
    public const BUDGET_SOURCE_PROJECT_TOTAL = 'project_total';
    public const BUDGET_SOURCE_SITE_PLAN = 'site_plan';
    public const BUDGET_SOURCE_QUOTE = 'accepted_quote';
    public const BUDGET_SOURCE_EQUAL_SPLIT = 'equal_split';
    public const BUDGET_SOURCE_NONE = 'none';

    public static array $budgetSourceLabels = [
        self::BUDGET_SOURCE_PROJECT_BUDGET => 'Buget pe etape',
        self::BUDGET_SOURCE_PROJECT_TOTAL => 'Buget total proiect',
        self::BUDGET_SOURCE_SITE_PLAN => 'Plan de santier',
        self::BUDGET_SOURCE_QUOTE => 'Oferta acceptata',
        self::BUDGET_SOURCE_EQUAL_SPLIT => 'Buget proiect impartit egal pe etape',
        self::BUDGET_SOURCE_NONE => 'Fara buget',
    ];

    public const HEALTH_OVER_BUDGET = 'over_budget';
    public const HEALTH_AT_RISK = 'at_risk';
    public const HEALTH_MISSING_COSTS = 'missing_costs';
    public const HEALTH_ON_TRACK = 'on_track';
    public const HEALTH_NO_BUDGET = 'no_budget';

    /**
     * A project or phase is flagged "De verificat" when its forecast final
     * cost runs this many percent over the budget.
     */
    public const AT_RISK_FORECAST_OVERRUN_PCT = 15;

    /** Kept for the page texts: same number as AT_RISK_FORECAST_OVERRUN_PCT. */
    public const AT_RISK_TOLERANCE_PTS = self::AT_RISK_FORECAST_OVERRUN_PCT;

    /**
     * From this progress on, the forecast follows the pace so far (cost
     * divided by progress). Before it, buying materials ahead of the works
     * would distort the pace, so the rest of the work is assumed at budget.
     */
    public const FORECAST_PACE_MIN_PROGRESS = 20;

    public const FORECAST_PACE = 'pace';
    public const FORECAST_REMAINING_AT_BUDGET = 'remaining_at_budget';
    public const FORECAST_PHASES = 'phases';

    public static array $forecastLabels = [
        self::FORECAST_PACE => 'la ritmul de pana acum',
        self::FORECAST_REMAINING_AT_BUDGET => 'restul lucrarii la buget',
        self::FORECAST_PHASES => 'suma estimarilor pe etape',
    ];

    /**
     * When work is this many points ahead of recorded spending (and at least
     * MISSING_COSTS_MIN_PROGRESS done), invoices or timesheets are most likely
     * missing: real projects rarely run that far under cost.
     */
    public const MISSING_COSTS_GAP_PTS = 30;
    public const MISSING_COSTS_MIN_PROGRESS = 25;

    public static array $healthLabels = [
        self::HEALTH_OVER_BUDGET => 'Peste buget',
        self::HEALTH_AT_RISK => 'De verificat',
        self::HEALTH_MISSING_COSTS => 'Costuri lipsa?',
        self::HEALTH_ON_TRACK => 'In grafic',
        self::HEALTH_NO_BUDGET => 'Doar urmarire costuri',
    ];

    /**
     * Project progress as the app already shows it on the dashboard: the
     * average progress of the project's phases. Null when there are no phases.
     */
    public static function progressPct(Project $project): ?int
    {
        $average = $project->phases()->avg('progress_pct');

        return $average === null ? null : (int) round((float) $average);
    }

    /**
     * Compares money spent with work done. A project whose costs are early in
     * the budget is not "under budget" - it is simply early. The useful
     * signal is spending that runs ahead of progress.
     *
     * @return array{forecast: ?float, forecast_method: ?string, forecast_label: ?string, forecast_vs_budget: ?float, consumed_pct: ?float, gap_pts: ?float, remaining: ?float, status: string, status_label: string}
     */
    public static function budgetHealth(?float $budget, float $actualTotal, ?int $progressPct, ?array $forecastOverride = null): array
    {
        $forecast = $forecastOverride ?? self::forecast($budget, $actualTotal, $progressPct);

        if ($budget === null || $budget <= 0) {
            return self::healthResult(null, null, null, self::HEALTH_NO_BUDGET, $forecast, $budget);
        }

        $consumedPct = round($actualTotal / $budget * 100, 1);
        $remaining = round($budget - $actualTotal, 2);
        $gapPts = $progressPct === null ? null : round($consumedPct - $progressPct, 1);

        if ($actualTotal > $budget) {
            $status = self::HEALTH_OVER_BUDGET;
        } elseif (
            $gapPts !== null
            && $progressPct >= self::MISSING_COSTS_MIN_PROGRESS
            && -$gapPts >= self::MISSING_COSTS_GAP_PTS
        ) {
            // Costs look incomplete: a forecast from them would be too low.
            $status = self::HEALTH_MISSING_COSTS;
            $forecast = ['amount' => null, 'method' => null];
        } elseif (
            // A phase not started yet is never "at risk": money spent before
            // the works is usually materials bought in advance.
            $progressPct !== null && $progressPct > 0
            && $forecast['amount'] !== null
            && $forecast['amount'] >= $budget * (1 + self::AT_RISK_FORECAST_OVERRUN_PCT / 100)
        ) {
            $status = self::HEALTH_AT_RISK;
        } else {
            $status = self::HEALTH_ON_TRACK;
        }

        return self::healthResult($consumedPct, $gapPts, $remaining, $status, $forecast, $budget);
    }

    /**
     * Budget, cost, progress and health of a whole project. The forecast is
     * the sum of the phase forecasts when the phases have budgets: the
     * average progress would let a phase not started yet distort the pace of
     * the others.
     *
     * @return array{budget: ?float, budget_info: array, actual: array, progress: ?int, health: array}
     */
    public static function projectHealth(Project $project): array
    {
        $budgetInfo = self::projectBudget($project);
        $actual = self::actualCosts($project);
        $progress = self::progressPct($project);

        return [
            'budget' => $budgetInfo['amount'],
            'budget_info' => $budgetInfo,
            'actual' => $actual,
            'progress' => $progress,
            'health' => self::budgetHealth($budgetInfo['amount'], $actual['total'], $progress, self::phasesForecast($project, $actual['total'])),
        ];
    }

    /**
     * Sum of the phase forecasts, plus the costs without a phase. Null when
     * no phase has a budget (the project-level formula applies then).
     *
     * @return array{amount: float, method: string}|null
     */
    public static function phasesForecast(Project $project, float $projectActual): ?array
    {
        $phases = $project->phases()->get(['id', 'name', 'progress_pct']);
        $total = 0.0;
        $withBudget = 0;
        $phaseActualSum = 0.0;

        foreach ($phases as $phase) {
            $budget = self::phaseBudget($project, $phase);
            $amount = $budget['source'] === self::BUDGET_SOURCE_NONE ? null : $budget['amount'];
            $actual = self::actualCosts($project, (int) $phase->id)['total'];
            $phaseActualSum += $actual;

            if (($amount ?? 0) > 0) {
                $withBudget++;
            }

            $health = self::budgetHealth($amount, $actual, (int) $phase->progress_pct);
            if ($health['forecast'] !== null) {
                $total += $health['forecast'];
            } else {
                // Missing costs or nothing to go on: the budget, never below what was spent.
                $total += max((float) ($amount ?? 0), $actual);
            }
        }

        if ($withBudget === 0) {
            return null;
        }

        // Costs not placed on a phase count as they are.
        $total += max(0, $projectActual - $phaseActualSum);

        return ['amount' => round(max($total, $projectActual), 2), 'method' => self::FORECAST_PHASES];
    }

    /**
     * Estimated final cost (EAC):
     * - from FORECAST_PACE_MIN_PROGRESS on: cost so far / progress;
     * - before it: cost so far + the budget of the work not done yet;
     * - never below what was already spent; null when it cannot be told.
     *
     * @return array{amount: ?float, method: ?string}
     */
    public static function forecast(?float $budget, float $actualTotal, ?int $progressPct): array
    {
        if ($progressPct === null) {
            return ['amount' => null, 'method' => null];
        }

        $progress = max(0, min(100, $progressPct)) / 100;

        if ($progressPct >= self::FORECAST_PACE_MIN_PROGRESS) {
            $amount = $progress >= 1 ? $actualTotal : $actualTotal / $progress;

            return ['amount' => round(max($amount, $actualTotal), 2), 'method' => self::FORECAST_PACE];
        }

        if ($budget === null || $budget <= 0) {
            return ['amount' => null, 'method' => null];
        }

        return [
            'amount' => round(max($actualTotal + $budget * (1 - $progress), $actualTotal), 2),
            'method' => self::FORECAST_REMAINING_AT_BUDGET,
        ];
    }

    private static function healthResult(?float $consumedPct, ?float $gapPts, ?float $remaining, string $status, array $forecast = ['amount' => null, 'method' => null], ?float $budget = null): array
    {
        $amount = $forecast['amount'];

        return [
            'forecast' => $amount,
            'forecast_method' => $forecast['method'],
            'forecast_label' => $forecast['method'] ? self::$forecastLabels[$forecast['method']] : null,
            // How much the forecast runs over (+) or under (-) the budget.
            'forecast_vs_budget' => ($amount !== null && $budget !== null && $budget > 0) ? round($amount - $budget, 2) : null,
            'consumed_pct' => $consumedPct,
            'gap_pts' => $gapPts,
            'remaining' => $remaining,
            'status' => $status,
            'status_label' => self::$healthLabels[$status],
        ];
    }

    /**
     * Actual net costs for a project, optionally limited to one phase.
     *
     * Equipment is not included: the app records equipment reservations
     * (planned), not real equipment hours, so there is no actual figure yet.
     *
     * @return array{materials: float, subcontractors: float, labor: float, total: float}
     */
    public static function actualCosts(Project $project, ?int $phaseId = null): array
    {
        // Read from the cost ledger, which the source records keep up to date
        // (see CostLedger). The per-source methods below compute the same
        // figures straight from the source tables and are used to verify it.
        $totals = CostEntry::query()
            ->where('tenant_id', $project->tenant_id)
            ->where('project_id', $project->id)
            ->when($phaseId !== null, fn ($query) => $query->where('phase_id', $phaseId))
            ->selectRaw('category, SUM(amount_net) as total')
            ->groupBy('category')
            ->pluck('total', 'category');

        return self::costArray(
            (float) ($totals[CostEntry::CATEGORY_MATERIALS] ?? 0),
            (float) ($totals[CostEntry::CATEGORY_SUBCONTRACTORS] ?? 0),
            (float) ($totals[CostEntry::CATEGORY_LABOR] ?? 0),
            (float) ($totals[CostEntry::CATEGORY_EQUIPMENT] ?? 0),
            (float) ($totals[CostEntry::CATEGORY_OTHER] ?? 0),
        );
    }

    /**
     * @return array{materials: float, subcontractors: float, labor: float, equipment: float, other: float, total: float}
     */
    private static function costArray(float $materials, float $subcontractors, float $labor, float $equipment, float $other): array
    {
        return [
            'materials' => round($materials, 2),
            'subcontractors' => round($subcontractors, 2),
            'labor' => round($labor, 2),
            'equipment' => round($equipment, 2),
            'other' => round($other, 2),
            'total' => round($materials + $subcontractors + $labor + $equipment + $other, 2),
        ];
    }

    /**
     * Same figures as actualCosts(), computed straight from the source
     * tables instead of the ledger. Used to check the ledger is in step.
     *
     * @return array{materials: float, subcontractors: float, labor: float, total: float}
     */
    public static function actualCostsFromSources(Project $project, ?int $phaseId = null): array
    {
        $byCategory = [
            CostEntry::CATEGORY_MATERIALS => self::actualMaterialsCost($project, $phaseId),
            CostEntry::CATEGORY_SUBCONTRACTORS => self::actualDocumentsCost($project, $phaseId),
            CostEntry::CATEGORY_LABOR => self::actualLaborCost($project, $phaseId),
            CostEntry::CATEGORY_EQUIPMENT => 0.0,
            CostEntry::CATEGORY_OTHER => 0.0,
        ];

        // Supplier invoices for something else than materials (services, ...).
        MaterialInvoice::query()
            ->where('tenant_id', $project->tenant_id)
            ->where('project_id', $project->id)
            ->when($phaseId !== null, fn ($query) => $query->where('phase_id', $phaseId))
            ->whereNotIn('id', \App\Support\CostAllocator::allocatedSourceIds((int) $project->tenant_id, MaterialInvoice::class))
            ->where(fn ($query) => $query->whereNull('payment_status')->orWhere('payment_status', '!=', 'cancelled'))
            ->whereNotNull('cost_category')
            ->where('cost_category', '!=', 'materials')
            ->get(['amount_net', 'amount_vat', 'amount_total', 'cost_category'])
            ->each(function (MaterialInvoice $invoice) use (&$byCategory) {
                $byCategory[$invoice->costCategory()] = ($byCategory[$invoice->costCategory()] ?? 0) + self::materialInvoiceNetAmount($invoice);
            });

        // Expenses on this project (not split).
        $allocatedExpenses = \App\Support\CostAllocator::allocatedSourceIds((int) $project->tenant_id, \App\Models\Expense::class);
        \App\Models\Expense::query()
            ->where('tenant_id', $project->tenant_id)
            ->where('project_id', $project->id)
            ->when($phaseId !== null, fn ($query) => $query->where('phase_id', $phaseId))
            ->whereNotIn('id', $allocatedExpenses)
            ->get(['category', 'amount_net'])
            ->each(function ($expense) use (&$byCategory) {
                $category = $expense->category ?: CostEntry::CATEGORY_OTHER;
                $byCategory[$category] = ($byCategory[$category] ?? 0) + (float) $expense->amount_net;
            });

        // Shares of costs split between projects (on no phase, or on the
        // documentation phase of each project).
        {
            $shares = [
                \App\Support\CostAllocator::allocatedToProject($project, MaterialInvoice::class, fn (MaterialInvoice $invoice) => ($invoice->trashed() || $invoice->payment_status === 'cancelled' || ! $invoice->project_id)
                    ? null : [self::materialInvoiceNetAmount($invoice), $invoice->costCategory()], $phaseId),
                \App\Support\CostAllocator::allocatedToProject($project, Document::class, fn (Document $document) => ($document->trashed() || ! in_array($document->type, self::COST_DOCUMENT_TYPES, true) || $document->payment_status === 'cancelled' || ! $document->project_id)
                    ? null : [self::documentNetAmount($document), CostEntry::CATEGORY_SUBCONTRACTORS], $phaseId),
                \App\Support\CostAllocator::allocatedToProject($project, \App\Models\Expense::class, fn ($expense) => [(float) $expense->amount_net, $expense->category ?: CostEntry::CATEGORY_OTHER], $phaseId),
            ];

            foreach ($shares as $share) {
                foreach ($share as $category => $amount) {
                    $byCategory[$category] = ($byCategory[$category] ?? 0) + $amount;
                }
            }
        }

        return self::costArray(
            $byCategory[CostEntry::CATEGORY_MATERIALS],
            $byCategory[CostEntry::CATEGORY_SUBCONTRACTORS],
            $byCategory[CostEntry::CATEGORY_LABOR],
            $byCategory[CostEntry::CATEGORY_EQUIPMENT],
            $byCategory[CostEntry::CATEGORY_OTHER],
        );
    }

    public static function actualMaterialsCost(Project $project, ?int $phaseId = null): float
    {
        return (float) MaterialInvoice::query()
            ->where('tenant_id', $project->tenant_id)
            ->where('project_id', $project->id)
            ->when($phaseId !== null, fn ($query) => $query->where('phase_id', $phaseId))
            ->whereNotIn('id', \App\Support\CostAllocator::allocatedSourceIds((int) $project->tenant_id, MaterialInvoice::class))
            ->where(function ($query) {
                $query->whereNull('payment_status')->orWhere('payment_status', '!=', 'cancelled');
            })
            ->where(fn ($query) => $query->whereNull('cost_category')->orWhere('cost_category', 'materials'))
            ->get(['amount_net', 'amount_vat', 'amount_total'])
            ->sum(fn (MaterialInvoice $invoice) => self::materialInvoiceNetAmount($invoice))
            // Material moved to or from another site carries its cost along.
            + (float) \App\Models\SiteStockMovement::query()
                ->where('tenant_id', $project->tenant_id)
                ->where('project_id', $project->id)
                ->whereIn('type', \App\Models\SiteStockMovement::TRANSFER_TYPES)
                ->when($phaseId !== null, fn ($query) => $query->where('phase_id', $phaseId))
                ->sum('amount_net');
    }

    public static function actualDocumentsCost(Project $project, ?int $phaseId = null): float
    {
        return (float) Document::query()
            ->where('tenant_id', $project->tenant_id)
            ->where('project_id', $project->id)
            ->whereIn('type', self::COST_DOCUMENT_TYPES)
            ->whereNotIn('id', \App\Support\CostAllocator::allocatedSourceIds((int) $project->tenant_id, Document::class))
            ->when($phaseId !== null, fn ($query) => $query->where('stage_id', $phaseId))
            ->where(function ($query) {
                $query->whereNull('payment_status')->orWhere('payment_status', '!=', 'cancelled');
            })
            ->get(['id', 'type', 'amount', 'type_data'])
            ->sum(fn (Document $document) => self::documentNetAmount($document));
    }

    public static function actualLaborCost(Project $project, ?int $phaseId = null): float
    {
        return (float) SiteStaffTimeEntry::query()
            ->where('tenant_id', $project->tenant_id)
            ->where('project_id', $project->id)
            ->when($phaseId !== null, function ($query) use ($phaseId) {
                $query->whereHas('staffPlan', fn ($planQuery) => $planQuery->where('phase_id', $phaseId));
            })
            ->with('staffPlan:id,hourly_rate')
            ->get(['id', 'staff_plan_id', 'hours_worked'])
            ->sum(fn (SiteStaffTimeEntry $entry) => (float) $entry->hours_worked * (float) ($entry->staffPlan?->hourly_rate ?? 0));
    }

    /**
     * Net value of a cost document.
     *
     * - resource_invoice: the amount is generated from the order (unit price x
     *   quantity), which is already net.
     * - invoice: the form stores a separate VAT %, so "Suma" is treated as the
     *   total with VAT and the VAT is taken out. Without a VAT % the amount is
     *   used as entered.
     */
    public const CONTRACT_NEAR_LIMIT_PCT = 90;

    public const CONTRACT_NO_VALUE = 'no_contract_value';
    public const CONTRACT_OK = 'ok';
    public const CONTRACT_NEAR_LIMIT = 'near_limit';
    public const CONTRACT_OVER = 'over';

    public static array $contractStatusLabels = [
        self::CONTRACT_NO_VALUE => 'Fara valoare contractata',
        self::CONTRACT_OK => 'In contract',
        self::CONTRACT_NEAR_LIMIT => 'Aproape de plafon',
        self::CONTRACT_OVER => 'Peste contract',
    ];

    /**
     * Contracted vs invoiced, per subcontractor on the project. Contracted is
     * the sum of the contract values on the contractor's site plans;
     * invoiced is the net total of the contractor's cost documents. A
     * contractor with invoices but no plan is listed too, so nothing is hidden.
     *
     * @return array<int, array{contractor_id: int, contractor_name: string, plan_ids: array<int, int>, contracted: ?float, invoiced: float, invoiced_pct: ?float, remaining: ?float, status: string, status_label: string}>
     */
    public static function subcontractorContracts(Project $project): array
    {
        $plans = SiteContractorPlan::query()
            ->where('tenant_id', $project->tenant_id)
            ->where('project_id', $project->id)
            ->with('contractor:id,name')
            ->get();

        $invoices = Document::query()
            ->where('tenant_id', $project->tenant_id)
            ->where('project_id', $project->id)
            ->whereNotNull('contractor_id')
            ->whereIn('type', self::COST_DOCUMENT_TYPES)
            ->where(function ($query) {
                $query->whereNull('payment_status')->orWhere('payment_status', '!=', 'cancelled');
            })
            ->with('contractor:id,name')
            ->get(['id', 'contractor_id', 'type', 'amount', 'type_data']);

        $contractorIds = $plans->pluck('contractor_id')->merge($invoices->pluck('contractor_id'))->unique()->filter()->values();

        return $contractorIds->map(function ($contractorId) use ($plans, $invoices) {
            $contractorPlans = $plans->where('contractor_id', $contractorId);
            $contractorInvoices = $invoices->where('contractor_id', $contractorId);

            $withValue = $contractorPlans->whereNotNull('contract_value');
            $contracted = $withValue->isNotEmpty() ? round((float) $withValue->sum('contract_value'), 2) : null;
            $invoiced = round((float) $contractorInvoices->sum(fn (Document $document) => self::documentNetAmount($document)), 2);

            $invoicedPct = ($contracted !== null && $contracted > 0) ? round($invoiced / $contracted * 100, 1) : null;

            if ($contracted === null) {
                $status = self::CONTRACT_NO_VALUE;
            } elseif ($invoiced > $contracted) {
                $status = self::CONTRACT_OVER;
            } elseif ($invoicedPct !== null && $invoicedPct >= self::CONTRACT_NEAR_LIMIT_PCT) {
                $status = self::CONTRACT_NEAR_LIMIT;
            } else {
                $status = self::CONTRACT_OK;
            }

            $name = $contractorPlans->first()?->contractor?->name
                ?? $contractorInvoices->first()?->contractor?->name
                ?? ('#' . $contractorId);

            return [
                'contractor_id' => (int) $contractorId,
                'contractor_name' => $name,
                'plan_ids' => $contractorPlans->pluck('id')->map(fn ($id) => (int) $id)->values()->all(),
                'contracted' => $contracted,
                'invoiced' => $invoiced,
                'invoiced_pct' => $invoicedPct,
                'remaining' => $contracted !== null ? round($contracted - $invoiced, 2) : null,
                'status' => $status,
                'status_label' => self::$contractStatusLabels[$status],
            ];
        })->sortByDesc('invoiced_pct')->values()->all();
    }

    public static function documentNetAmount(Document $document): float
    {
        $amount = (float) ($document->amount ?? 0);

        if ($document->type !== 'invoice') {
            return $amount;
        }

        $vatPct = $document->type_data['tva_pct'] ?? null;

        if (! is_numeric($vatPct) || (float) $vatPct <= 0) {
            return $amount;
        }

        return round($amount / (1 + ((float) $vatPct / 100)), 2);
    }

    public static function materialInvoiceNetAmount(MaterialInvoice $invoice): float
    {
        if ($invoice->amount_net !== null) {
            return (float) $invoice->amount_net;
        }

        return max(0, (float) ($invoice->amount_total ?? 0) - (float) ($invoice->amount_vat ?? 0));
    }

    /**
     * The project's active cost budget version, if it has one.
     */
    public static function activeBudget(Project $project): ?ProjectBudget
    {
        return ProjectBudget::query()
            ->where('tenant_id', $project->tenant_id)
            ->where('project_id', $project->id)
            ->where('is_active', true)
            ->latest('version')
            ->first();
    }

    /**
     * Net cost budget of the whole project: the active budget per phase when
     * there is one, otherwise the single total_budget figure.
     *
     * @return array{amount: ?float, source: string, source_label: string}
     */
    public static function projectBudget(Project $project): array
    {
        $budget = self::activeBudget($project);

        if ($budget) {
            return self::budgetResult($budget->total(), self::BUDGET_SOURCE_PROJECT_BUDGET);
        }

        if ($project->total_budget !== null) {
            return self::budgetResult((float) $project->total_budget, self::BUDGET_SOURCE_PROJECT_TOTAL);
        }

        return ['amount' => null, 'source' => self::BUDGET_SOURCE_NONE, 'source_label' => self::$budgetSourceLabels[self::BUDGET_SOURCE_NONE]];
    }

    /**
     * Net cost budget for one phase, from the most specific source available:
     *
     * 0. the project's active budget per phase (generated from the accepted
     *    quote, editable) - when it exists it is authoritative, even if it
     *    gives this phase nothing;
     * 1. the site plan for that phase (labour, materials, equipment, manual lines);
     * 2. the cost lines of the latest accepted quote whose WBS stage matches the phase name;
     * 3. the project budget split equally across phases (the old behaviour, kept as last resort).
     *
     * @return array{amount: float, source: string, source_label: string}
     */
    public static function phaseBudget(Project $project, ProjectPhase $phase): array
    {
        $activeBudget = self::activeBudget($project);
        if ($activeBudget) {
            $amount = (float) $activeBudget->lines()->where('phase_id', $phase->id)->sum('amount');

            return self::budgetResult($amount, self::BUDGET_SOURCE_PROJECT_BUDGET);
        }

        $fromPlan = self::phasePlannedCost($project, $phase);
        if ($fromPlan > 0) {
            return self::budgetResult($fromPlan, self::BUDGET_SOURCE_SITE_PLAN);
        }

        $fromQuote = self::phaseQuoteCost($project, $phase);
        if ($fromQuote > 0) {
            return self::budgetResult($fromQuote, self::BUDGET_SOURCE_QUOTE);
        }

        $projectBudget = (float) ($project->total_budget ?? 0);
        if ($projectBudget > 0) {
            $phaseCount = max(1, (int) $project->phases()->count());

            return self::budgetResult($projectBudget / $phaseCount, self::BUDGET_SOURCE_EQUAL_SPLIT);
        }

        return self::budgetResult(0, self::BUDGET_SOURCE_NONE);
    }

    public static function phasePlannedCost(Project $project, ProjectPhase $phase): float
    {
        $labor = SiteStaffPlan::query()
            ->where('project_id', $project->id)
            ->where('phase_id', $phase->id)
            ->get()
            ->sum(fn (SiteStaffPlan $plan) => LaborCostEstimator::estimate($plan));

        $materials = SiteMaterialPlan::query()
            ->where('project_id', $project->id)
            ->where('phase_id', $phase->id)
            ->get(['planned_quantity', 'unit_price'])
            ->sum(fn (SiteMaterialPlan $plan) => (float) $plan->planned_quantity * (float) ($plan->unit_price ?? 0));

        $equipment = SiteEquipmentPlan::query()
            ->where('project_id', $project->id)
            ->where('phase_id', $phase->id)
            ->with('equipment:id,cost_per_hour')
            ->get()
            ->sum(fn (SiteEquipmentPlan $plan) => EquipmentCostEstimator::estimate($plan));

        // Same rule as the site organisation budget summary: a manual "labor"
        // line would double-count the staff plan estimate.
        $manual = (float) SiteBudgetPlan::query()
            ->where('project_id', $project->id)
            ->where('phase_id', $phase->id)
            ->where('category', '!=', 'labor')
            ->sum('estimated_cost');

        return round($labor + $materials + $equipment + $manual, 2);
    }

    public static function phaseQuoteCost(Project $project, ProjectPhase $phase): float
    {
        $quote = Quote::query()
            ->where('tenant_id', $project->tenant_id)
            ->where('project_id', $project->id)
            ->where('status', 'accepted')
            ->latest('accepted_at')
            ->latest('id')
            ->with('items')
            ->first();

        if (! $quote) {
            return 0.0;
        }

        $phaseName = self::normalizeName($phase->name);

        return round((float) $quote->items
            ->filter(fn ($item) => self::normalizeName((string) ($item->stage_name ?? '')) === $phaseName)
            ->sum(fn ($item) => (float) ($item->line_cost_total ?? 0)), 2);
    }

    private static function budgetResult(float $amount, string $source): array
    {
        return [
            'amount' => round($amount, 2),
            'source' => $source,
            'source_label' => self::$budgetSourceLabels[$source],
        ];
    }

    private static function normalizeName(string $value): string
    {
        return mb_strtolower(trim(preg_replace('/\s+/u', ' ', $value) ?? ''));
    }
}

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
     * How many percentage points spending may run ahead of physical progress
     * before a project is flagged. Buying materials ahead of the works is
     * normal, so a small lead is not a warning.
     */
    public const AT_RISK_TOLERANCE_PTS = 15;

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
        self::HEALTH_NO_BUDGET => 'Fara buget',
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
     * @return array{consumed_pct: ?float, gap_pts: ?float, remaining: ?float, status: string, status_label: string}
     */
    public static function budgetHealth(?float $budget, float $actualTotal, ?int $progressPct): array
    {
        if ($budget === null || $budget <= 0) {
            return self::healthResult(null, null, null, self::HEALTH_NO_BUDGET);
        }

        $consumedPct = round($actualTotal / $budget * 100, 1);
        $remaining = round($budget - $actualTotal, 2);
        $gapPts = $progressPct === null ? null : round($consumedPct - $progressPct, 1);

        if ($actualTotal > $budget) {
            $status = self::HEALTH_OVER_BUDGET;
        } elseif ($gapPts !== null && $gapPts >= self::AT_RISK_TOLERANCE_PTS) {
            $status = self::HEALTH_AT_RISK;
        } elseif (
            $gapPts !== null
            && $progressPct >= self::MISSING_COSTS_MIN_PROGRESS
            && -$gapPts >= self::MISSING_COSTS_GAP_PTS
        ) {
            $status = self::HEALTH_MISSING_COSTS;
        } else {
            $status = self::HEALTH_ON_TRACK;
        }

        return self::healthResult($consumedPct, $gapPts, $remaining, $status);
    }

    private static function healthResult(?float $consumedPct, ?float $gapPts, ?float $remaining, string $status): array
    {
        return [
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

        $materials = (float) ($totals[CostEntry::CATEGORY_MATERIALS] ?? 0);
        $subcontractors = (float) ($totals[CostEntry::CATEGORY_SUBCONTRACTORS] ?? 0);
        $labor = (float) ($totals[CostEntry::CATEGORY_LABOR] ?? 0);

        return [
            'materials' => round($materials, 2),
            'subcontractors' => round($subcontractors, 2),
            'labor' => round($labor, 2),
            'total' => round($materials + $subcontractors + $labor, 2),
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
        $materials = self::actualMaterialsCost($project, $phaseId);
        $subcontractors = self::actualDocumentsCost($project, $phaseId);
        $labor = self::actualLaborCost($project, $phaseId);

        return [
            'materials' => round($materials, 2),
            'subcontractors' => round($subcontractors, 2),
            'labor' => round($labor, 2),
            'total' => round($materials + $subcontractors + $labor, 2),
        ];
    }

    public static function actualMaterialsCost(Project $project, ?int $phaseId = null): float
    {
        return (float) MaterialInvoice::query()
            ->where('tenant_id', $project->tenant_id)
            ->where('project_id', $project->id)
            ->when($phaseId !== null, fn ($query) => $query->where('phase_id', $phaseId))
            ->where(function ($query) {
                $query->whereNull('payment_status')->orWhere('payment_status', '!=', 'cancelled');
            })
            ->get(['amount_net', 'amount_vat', 'amount_total'])
            ->sum(fn (MaterialInvoice $invoice) => self::materialInvoiceNetAmount($invoice));
    }

    public static function actualDocumentsCost(Project $project, ?int $phaseId = null): float
    {
        return (float) Document::query()
            ->where('tenant_id', $project->tenant_id)
            ->where('project_id', $project->id)
            ->whereIn('type', self::COST_DOCUMENT_TYPES)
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

<?php

namespace App\Support;

use App\Models\CostAllocation;
use App\Models\CostEntry;
use App\Models\PermitItem;
use App\Models\Project;
use App\Models\ProjectBudget;
use App\Models\ProjectBudgetLine;
use App\Models\ProjectGroup;
use App\Models\ProjectPhase;
use App\Models\Scopes\TenantScope;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Phase "Documentatie si autorizare": the checklist of papers before work
 * starts, for one project or for a whole site, and the phase in each project
 * that carries what they cost.
 */
class PermitChecklist
{
    public const EXPIRING_DAYS = 30;

    public const BUDGET_LINE_DESCRIPTION = 'Documentatie si autorizare (din lista de acte)';

    /**
     * The usual way to a building permit in Romania. Everything is editable:
     * the certificate of urbanism says which approvals a site really needs.
     *
     * @var array<int, array{0: string, 1: ?string, 2: bool}> name, authority, needed before start
     */
    public const TEMPLATE = [
        ['Certificat de urbanism', 'Primaria / Consiliul Judetean', true],
        ['Extras de carte funciara', 'OCPI', true],
        ['Ridicare topografica vizata OCPI', 'OCPI', true],
        ['Studiu geotehnic', null, true],
        ['Aviz alimentare cu apa si canalizare', 'Operatorul de apa-canal', true],
        ['Aviz / ATR energie electrica', 'Distribuitorul de energie', true],
        ['Aviz gaze naturale', 'Distribuitorul de gaze', true],
        ['Acord / decizie de mediu', 'Agentia pentru Protectia Mediului', true],
        ['Aviz securitate la incendiu', 'ISU', true],
        ['Aviz / notificare sanatate publica', 'DSP', true],
        ['Alte avize cerute prin certificatul de urbanism', null, true],
        ['Proiect pentru autorizarea executarii lucrarilor (DTAC)', 'Proiectant', true],
        ['Verificarea proiectului', 'Verificatori atestati', true],
        ['Autorizatie de construire', 'Primaria / Consiliul Judetean', true],
        ['Taxa pentru autorizatia de construire', 'Primaria', true],
        ['Cote ISC si Casa Sociala a Constructorilor', 'ISC / CSC', true],
        ['Contract diriginte de santier', null, true],
        ['Anunt de incepere a lucrarilor', 'Primaria si ISC', true],
        ['Proiect tehnic si detalii de executie (PT + DE)', 'Proiectant', false],
        ['Panou de identificare a investitiei', null, false],
    ];

    /**
     * Adds the documentation phase to each project (first in the list) and,
     * if the checklist is empty, the usual papers. Shared services and fees
     * already split between these projects move to the new phases.
     *
     * @param  Collection<int, Project>  $projects
     * @return array{phases: int, items: int, moved: int}
     */
    public static function start(Collection $projects, ?Project $project, ?ProjectGroup $group): array
    {
        $tenantId = (int) ($project?->tenant_id ?? $group?->tenant_id);

        $result = DB::transaction(function () use ($projects, $project, $group, $tenantId) {
            $phases = 0;
            foreach ($projects as $each) {
                if (self::ensurePhase($each)) {
                    $phases++;
                }
            }

            $items = 0;
            $owner = self::ownerQuery($tenantId, $project, $group);
            if (! (clone $owner)->exists()) {
                foreach (self::TEMPLATE as $index => [$name, $authority, $beforeStart]) {
                    PermitItem::create([
                        'tenant_id' => $tenantId,
                        'project_id' => $project?->id,
                        'project_group_id' => $project ? null : $group?->id,
                        'name' => $name,
                        'authority' => $authority,
                        'status' => PermitItem::STATUS_TODO,
                        'required_before_start' => $beforeStart,
                        'sort_order' => ($index + 1) * 10,
                    ]);
                    $items++;
                }
            }

            return ['phases' => $phases, 'items' => $items];
        });

        $result['moved'] = self::moveSharedCosts($tenantId, $projects->pluck('id')->map(fn ($id) => (int) $id)->all());
        self::syncProgress($project, $group);

        return $result;
    }

    /**
     * The documentation phase of a project, made first if missing. A phase
     * already called "Documentatie..." is used as it is.
     */
    public static function ensurePhase(Project $project): bool
    {
        if ($project->phases()->where('kind', ProjectPhase::KIND_DOCUMENTATION)->exists()) {
            return false;
        }

        $existing = $project->phases()->get(['id', 'name'])->first(
            fn (ProjectPhase $phase) => str_starts_with(mb_strtolower(BudgetSpreadsheetImporter::normalize($phase->name)), 'documentatie')
        );

        if ($existing) {
            $existing->update(['kind' => ProjectPhase::KIND_DOCUMENTATION]);
        } else {
            $project->phases()->increment('order');
            ProjectPhase::create([
                'project_id' => $project->id,
                'name' => ProjectPhase::DOCUMENTATION_NAME,
                'type' => 'custom',
                'kind' => ProjectPhase::KIND_DOCUMENTATION,
                'status' => 'pending',
                'progress_pct' => 0,
                'order' => 0,
            ]);
        }

        // Single-project services and fees with no phase go on it too.
        foreach (self::unphasedOwnCosts($project) as $source) {
            $source->update([$source instanceof \App\Models\Document ? 'stage_id' : 'phase_id' => self::phaseId($project)]);
        }

        return true;
    }

    /**
     * Split services and fees between these projects that are on no phase
     * go on the documentation phases.
     */
    public static function moveSharedCosts(int $tenantId, array $projectIds): int
    {
        $moved = 0;

        CostAllocation::withoutGlobalScope(TenantScope::class)
            ->where('tenant_id', $tenantId)
            ->whereNull('phase_kind')
            ->whereHas('lines', fn ($query) => $query->whereIn('project_id', $projectIds))
            ->get()
            ->each(function (CostAllocation $allocation) use (&$moved) {
                $class = \Illuminate\Database\Eloquent\Relations\Relation::getMorphedModel($allocation->source_type) ?? $allocation->source_type;
                if (! class_exists($class)) {
                    return;
                }

                $source = $class::withoutGlobalScope(TenantScope::class)->find($allocation->source_id);
                if ($source && CostAllocator::defaultPhaseKind($source) === ProjectPhase::KIND_DOCUMENTATION) {
                    CostAllocator::setPhaseKind($source, ProjectPhase::KIND_DOCUMENTATION);
                    $moved++;
                }
            });

        // Allocations already marked are rewritten: the phases may be new.
        CostAllocation::withoutGlobalScope(TenantScope::class)
            ->where('tenant_id', $tenantId)
            ->where('phase_kind', ProjectPhase::KIND_DOCUMENTATION)
            ->whereHas('lines', fn ($query) => $query->whereIn('project_id', $projectIds))
            ->get()
            ->each(function (CostAllocation $allocation) {
                $class = \Illuminate\Database\Eloquent\Relations\Relation::getMorphedModel($allocation->source_type) ?? $allocation->source_type;
                $source = class_exists($class) ? $class::withoutGlobalScope(TenantScope::class)->find($allocation->source_id) : null;
                if ($source) {
                    CostAllocator::setPhaseKind($source, ProjectPhase::KIND_DOCUMENTATION);
                }
            });

        return $moved;
    }

    /**
     * The documentation phase advances with the checklist: 12 of 20 papers
     * done is 60%; all done completes the phase.
     */
    public static function syncProgress(?Project $project, ?ProjectGroup $group): void
    {
        $items = PermitItem::query()
            ->when($project, fn ($query) => $query->where('project_id', $project->id))
            ->when(! $project, fn ($query) => $query->whereNull('project_id')->where('project_group_id', $group?->id))
            ->get();
        if ($items->isEmpty()) {
            return;
        }

        $progress = (int) floor(100 * $items->filter(fn (PermitItem $item) => $item->isDone())->count() / $items->count());
        $projectIds = $project ? [(int) $project->id] : $group->projects()->pluck('id')->map(fn ($id) => (int) $id)->all();

        foreach (ProjectPhase::documentationPhaseIds($projectIds) as $phaseId) {
            $phase = ProjectPhase::query()->find($phaseId);
            $phase?->update([
                'progress_pct' => $progress,
                'status' => $progress >= 100 ? 'completed' : ($progress > 0 ? 'in_progress' : 'pending'),
            ]);
        }
    }

    public static function phaseId(Project $project): ?int
    {
        return ProjectPhase::documentationPhaseIds([(int) $project->id])[(int) $project->id] ?? null;
    }

    /**
     * The checklist that applies to a project: its own, or its site's.
     *
     * @return array{items: Collection<int, PermitItem>, group: ?ProjectGroup}
     */
    public static function forProject(Project $project): array
    {
        $own = PermitItem::query()->where('project_id', $project->id)->orderBy('sort_order')->orderBy('id')->get();
        if ($own->isNotEmpty() || ! $project->project_group_id) {
            return ['items' => $own, 'group' => null];
        }

        $group = ProjectGroup::query()->find($project->project_group_id);

        return ['items' => $group ? $group->permitItems()->get() : collect(), 'group' => $group];
    }

    /**
     * Counts for the banner and the page.
     *
     * @param  Collection<int, PermitItem>  $items
     */
    public static function summary(Collection $items, ?Carbon $today = null): ?array
    {
        if ($items->isEmpty()) {
            return null;
        }

        $today = ($today ?? now())->copy()->startOfDay();
        $active = $items->where('status', '!=', PermitItem::STATUS_NOT_NEEDED);

        $missing = $items->filter(fn (PermitItem $item) => $item->required_before_start && ! $item->isDone());
        $expired = $active->filter(fn (PermitItem $item) => $item->expires_on && $item->expires_on->lt($today));
        $expiring = $active->filter(fn (PermitItem $item) => $item->expires_on && $item->expires_on->gte($today) && $item->expires_on->lte($today->copy()->addDays(self::EXPIRING_DAYS)));

        return [
            'total' => $items->count(),
            'done' => $items->filter(fn (PermitItem $item) => $item->isDone())->count(),
            'missing_before_start' => $missing->count(),
            'missing_names' => $missing->pluck('name')->take(3)->values()->all(),
            'ready_to_start' => $missing->isEmpty() && $expired->isEmpty(),
            'expired' => $expired->map(fn (PermitItem $item) => ['name' => $item->name, 'date' => $item->expires_on->format('Y-m-d')])->values()->all(),
            'expiring' => $expiring->sortBy('expires_on')->map(fn (PermitItem $item) => [
                'name' => $item->name,
                'date' => $item->expires_on->format('Y-m-d'),
                'days' => (int) $today->diffInDays($item->expires_on),
            ])->values()->all(),
            'estimated' => round((float) $active->sum(fn (PermitItem $item) => (float) $item->estimated_cost), 2),
        ];
    }

    /**
     * Costs that can be linked to a paper: what is recorded on these
     * projects, one entry per invoice / expense (a split cost counts whole).
     *
     * @param  array<int, int>  $projectIds
     * @return Collection<int, array{value: string, label: string, amount: float}>
     */
    public static function costOptions(int $tenantId, array $projectIds): Collection
    {
        return CostEntry::withoutGlobalScope(TenantScope::class)
            ->where('tenant_id', $tenantId)
            ->whereIn('project_id', $projectIds)
            ->whereIn('category', [CostEntry::CATEGORY_OTHER, CostEntry::CATEGORY_SUBCONTRACTORS, CostEntry::CATEGORY_EQUIPMENT])
            ->orderByDesc('incurred_on')
            ->get(['source_type', 'source_id', 'description', 'amount_net', 'incurred_on'])
            ->groupBy(fn (CostEntry $entry) => $entry->source_type . ':' . $entry->source_id)
            ->map(function (Collection $entries, string $value) {
                $first = $entries->first();
                $label = preg_replace('/ · cota .*$/u', '', (string) $first->description);

                return [
                    'value' => $value,
                    'label' => trim(($first->incurred_on ? Carbon::parse($first->incurred_on)->format('Y-m-d') . ' · ' : '') . $label),
                    'amount' => round((float) $entries->sum('amount_net'), 2),
                ];
            })
            ->take(200)
            ->values();
    }

    /**
     * What a linked cost weighs on these projects (their shares only).
     *
     * @param  array<int, int>  $projectIds
     */
    public static function linkedCost(PermitItem $item, array $projectIds): ?float
    {
        if (! $item->cost_source_type || ! $item->cost_source_id) {
            return null;
        }

        return round((float) CostEntry::withoutGlobalScope(TenantScope::class)
            ->where('tenant_id', $item->tenant_id)
            ->where('source_type', $item->cost_source_type)
            ->where('source_id', $item->cost_source_id)
            ->whereIn('project_id', $projectIds)
            ->sum('amount_net'), 2);
    }

    /**
     * Puts the estimated total on the documentation phase of each project's
     * cost budget, as a new budget version (the old lines are kept).
     *
     * @param  array<int, float>  $amounts  project id => amount
     */
    public static function putInBudget(array $amounts, ?int $userId): int
    {
        $updated = 0;

        DB::transaction(function () use ($amounts, $userId, &$updated) {
            foreach ($amounts as $projectId => $amount) {
                $project = Project::query()->findOrFail($projectId);
                self::ensurePhase($project);
                $phaseId = self::phaseId($project);

                $active = ProjectBudget::query()->where('project_id', $project->id)->where('is_active', true)->latest('version')->first();
                $lines = $active
                    ? $active->lines()->get()->reject(fn (ProjectBudgetLine $line) => $line->description === self::BUDGET_LINE_DESCRIPTION)
                    : collect();

                ProjectBudget::query()->where('project_id', $project->id)->where('is_active', true)->update(['is_active' => false]);

                $budget = ProjectBudget::create([
                    'tenant_id' => $project->tenant_id,
                    'project_id' => $project->id,
                    'version' => (int) ProjectBudget::query()->where('project_id', $project->id)->max('version') + 1,
                    'source' => $active?->source ?? ProjectBudget::SOURCE_MANUAL,
                    'quote_id' => $active?->quote_id,
                    'is_active' => true,
                    'notes' => 'Adaugat bugetul etapei Documentatie si autorizare.',
                    'created_by' => $userId,
                ]);

                foreach ($lines as $line) {
                    ProjectBudgetLine::create([
                        'tenant_id' => $project->tenant_id,
                        'project_budget_id' => $budget->id,
                        'phase_id' => $line->phase_id,
                        'stage_name' => $line->stage_name,
                        'category' => $line->category,
                        'description' => $line->description,
                        'amount' => $line->amount,
                    ]);
                }

                if ($amount > 0) {
                    ProjectBudgetLine::create([
                        'tenant_id' => $project->tenant_id,
                        'project_budget_id' => $budget->id,
                        'phase_id' => $phaseId,
                        'stage_name' => ProjectPhase::DOCUMENTATION_NAME,
                        'category' => CostEntry::CATEGORY_OTHER,
                        'description' => self::BUDGET_LINE_DESCRIPTION,
                        'amount' => round($amount, 2),
                    ]);
                }

                $updated++;
            }
        });

        return $updated;
    }

    private static function ownerQuery(int $tenantId, ?Project $project, ?ProjectGroup $group)
    {
        return PermitItem::query()
            ->where('tenant_id', $tenantId)
            ->when($project, fn ($query) => $query->where('project_id', $project->id))
            ->when(! $project, fn ($query) => $query->whereNull('project_id')->where('project_group_id', $group?->id));
    }

    /**
     * @return array<int, \Illuminate\Database\Eloquent\Model>
     */
    private static function unphasedOwnCosts(Project $project): array
    {
        $allocatedInvoices = CostAllocator::allocatedSourceIds((int) $project->tenant_id, \App\Models\MaterialInvoice::class);
        $allocatedExpenses = CostAllocator::allocatedSourceIds((int) $project->tenant_id, \App\Models\Expense::class);

        return array_merge(
            \App\Models\MaterialInvoice::query()->where('project_id', $project->id)->whereNull('phase_id')
                ->where('cost_category', CostEntry::CATEGORY_OTHER)->whereNotIn('id', $allocatedInvoices)->get()->all(),
            \App\Models\Expense::query()->where('project_id', $project->id)->whereNull('phase_id')
                ->where('category', CostEntry::CATEGORY_OTHER)->whereNotIn('id', $allocatedExpenses)->get()->all(),
        );
    }
}

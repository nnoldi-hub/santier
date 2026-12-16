<?php

namespace App\Support;

use App\Models\AllocationKey;
use App\Models\ContractorOffer;
use App\Models\CostEntry;
use App\Models\Document;
use App\Models\Expense;
use App\Models\MaterialInvoice;
use App\Models\Project;
use App\Models\ProjectGroup;
use App\Models\ProjectPhase;
use App\Models\Scopes\TenantScope;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Builders' offers and contracts: the accepted offer is the budget of its
 * phase in each project of its scope, and the builder's invoices (matched by
 * CUI) are counted against it.
 */
class ContractorOffers
{
    public const KIND_PREFIX = 'contract:';

    /** @var array<int, class-string<Model>> */
    public const SOURCES = [MaterialInvoice::class, Expense::class, Document::class];

    /**
     * Projects an offer is for: its project, or all the projects of its site.
     *
     * @return array<int, int>
     */
    public static function projectIds(ContractorOffer $offer): array
    {
        if ($offer->project_id) {
            return [(int) $offer->project_id];
        }

        return Project::withoutGlobalScope(TenantScope::class)
            ->where('tenant_id', $offer->tenant_id)
            ->where('project_group_id', $offer->project_group_id)
            ->pluck('id')->map(fn ($id) => (int) $id)->all();
    }

    /**
     * Contract value per project, in lei: all of it on a single project, or
     * split with the offer's key on a site.
     *
     * @return array<int, float>
     */
    public static function amounts(ContractorOffer $offer, ?float $value = null): array
    {
        $value ??= $offer->contractValueRon();

        if ($offer->project_id) {
            return [(int) $offer->project_id => round($value, 2)];
        }

        $key = $offer->allocation_key_id ? AllocationKey::withoutGlobalScope(TenantScope::class)->find($offer->allocation_key_id) : null;
        if (! $key) {
            throw new RuntimeException('Alege cheia dupa care se imparte contractul pe hale.');
        }

        return CostAllocator::amounts($value, $key->shares());
    }

    /**
     * Accepts the offer: other offers for the same work are rejected, the
     * phase is made in each project, the budget line is set, the builder's
     * invoices already recorded are linked.
     */
    public static function accept(ContractorOffer $offer, ?int $userId): void
    {
        DB::transaction(function () use ($offer, $userId) {
            $amounts = self::amounts($offer, $offer->contractValueRon());

            $offer->update(['status' => ContractorOffer::STATUS_ACCEPTED, 'accepted_on' => $offer->accepted_on ?? now()->toDateString()]);

            ContractorOffer::query()
                ->where('tenant_id', $offer->tenant_id)
                ->where('id', '!=', $offer->id)
                ->where('status', ContractorOffer::STATUS_RECEIVED)
                ->where(fn ($query) => $offer->project_id ? $query->where('project_id', $offer->project_id) : $query->where('project_group_id', $offer->project_group_id))
                ->get()
                ->filter(fn (ContractorOffer $other) => self::sameWork($other->work, $offer->work))
                ->each(fn (ContractorOffer $other) => $other->update(['status' => ContractorOffer::STATUS_REJECTED]));

            self::writeBudget($offer, $amounts, $userId);
        });

        self::linkExisting($offer);
    }

    /**
     * Back to "received": the budget line goes, the invoices are unlinked.
     */
    public static function withdraw(ContractorOffer $offer, ?int $userId, string $status = ContractorOffer::STATUS_RECEIVED): void
    {
        $wasAccepted = $offer->isAccepted();

        DB::transaction(function () use ($offer, $userId, $status, $wasAccepted) {
            if ($wasAccepted) {
                foreach (self::projectIds($offer) as $projectId) {
                    $project = Project::withoutGlobalScope(TenantScope::class)->find($projectId);
                    if ($project) {
                        BudgetLines::put($project, self::budgetDescription($offer), null, $offer->phaseName(), $offer->category, 0, $userId, 'Scos contractul ' . $offer->contractor_name . ' – ' . $offer->work . '.');
                    }
                }
            }

            $offer->update(['status' => $status, 'accepted_on' => null]);
        });

        foreach (self::linkedSources($offer) as $source) {
            self::unlink($source);
        }
    }

    /**
     * After an amendment or a change of value: the budget follows.
     */
    public static function refreshBudget(ContractorOffer $offer, ?int $userId): void
    {
        if ($offer->isAccepted()) {
            $offer->load('amendments');
            self::writeBudget($offer, self::amounts($offer), $userId);
        }
    }

    /**
     * Links a new invoice / expense / document to the one accepted contract
     * of its builder on its projects. Nothing when none or several match.
     */
    public static function autoLink(Model $source): void
    {
        if (! self::isSource($source) || $source->contractor_offer_id) {
            return;
        }

        $offers = self::candidates($source);
        if ($offers->count() === 1) {
            self::link($source, $offers->first());
        }
    }

    /**
     * Invoices of this builder already recorded on the contract's projects.
     */
    public static function linkExisting(ContractorOffer $offer): int
    {
        $linked = 0;

        foreach (self::unlinkedMatches($offer) as $source) {
            if (self::candidates($source)->count() === 1) {
                self::link($source, $offer);
                $linked++;
            }
        }

        return $linked;
    }

    /**
     * Same builder, same projects, not linked to any contract.
     *
     * @return Collection<int, Model>
     */
    public static function unlinkedMatches(ContractorOffer $offer): Collection
    {
        $projectIds = self::projectIds($offer);
        $sources = collect();

        foreach (self::SOURCES as $class) {
            $query = $class::withoutGlobalScope(TenantScope::class)
                ->where('tenant_id', $offer->tenant_id)
                ->whereNull('contractor_offer_id');

            $query = match ($class) {
                MaterialInvoice::class => $offer->contractor_cui ? $query->where('supplier_cui', $offer->contractor_cui) : null,
                Expense::class => $offer->contractor_cui ? $query->where('payee_cui', $offer->contractor_cui) : null,
                Document::class => $offer->contractor_id ? $query->where('contractor_id', $offer->contractor_id) : null,
            };
            if (! $query) {
                continue;
            }

            $ids = $query->pluck('id');
            if ($ids->isEmpty()) {
                continue;
            }

            $onProjects = CostEntry::withoutGlobalScope(TenantScope::class)
                ->where('source_type', (new $class())->getMorphClass())
                ->whereIn('source_id', $ids)
                ->whereIn('project_id', $projectIds)
                ->distinct()
                ->pluck('source_id');

            $sources = $sources->concat($class::withoutGlobalScope(TenantScope::class)->whereIn('id', $onProjects)->get());
        }

        return $sources;
    }

    public static function link(Model $source, ContractorOffer $offer): void
    {
        $source->forceFill(['contractor_offer_id' => $offer->id])->saveQuietly();

        if (CostAllocator::for($source)) {
            CostAllocator::setPhaseKind($source, self::KIND_PREFIX . $offer->id);

            return;
        }

        // On the contract's phase, when it has none.
        $phaseField = $source instanceof Document ? 'stage_id' : 'phase_id';
        if (! $source->{$phaseField} && $source->project_id) {
            $phaseId = self::phaseIds($offer, [(int) $source->project_id])[(int) $source->project_id] ?? null;
            if ($phaseId) {
                $source->forceFill([$phaseField => $phaseId])->saveQuietly();
            }
        }

        CostLedger::sync($source);
    }

    public static function unlink(Model $source): void
    {
        $source->forceFill(['contractor_offer_id' => null])->saveQuietly();

        if (CostAllocator::for($source)) {
            CostAllocator::setPhaseKind($source, CostAllocator::defaultPhaseKind($source));
        }
    }

    /**
     * The contract's phase in each project (by name).
     *
     * @param  array<int, int>  $projectIds
     * @return array<int, int>
     */
    public static function phaseIds(ContractorOffer $offer, array $projectIds): array
    {
        $name = self::normalize($offer->phaseName());

        return ProjectPhase::query()
            ->whereIn('project_id', $projectIds)
            ->get(['id', 'project_id', 'name'])
            ->filter(fn (ProjectPhase $phase) => self::normalize($phase->name) === $name)
            ->sortBy('id')
            ->mapWithKeys(fn (ProjectPhase $phase) => [(int) $phase->project_id => (int) $phase->id])
            ->all();
    }

    /**
     * For CostAllocator: the shares of a split invoice linked to a contract go
     * on the contract's phase.
     *
     * @param  array<int, int>  $projectIds
     * @return array<int, int>
     */
    public static function phaseIdsForKind(string $kind, array $projectIds): array
    {
        $offer = ContractorOffer::withoutGlobalScope(TenantScope::class)->find((int) substr($kind, strlen(self::KIND_PREFIX)));

        return $offer ? self::phaseIds($offer, $projectIds) : [];
    }

    /**
     * Invoiced so far against the contract, in lei (all its projects).
     */
    public static function invoiced(ContractorOffer $offer, ?array $projectIds = null): float
    {
        $total = 0.0;

        foreach (self::SOURCES as $class) {
            $ids = $class::withoutGlobalScope(TenantScope::class)->where('contractor_offer_id', $offer->id)->pluck('id');
            if ($ids->isEmpty()) {
                continue;
            }

            $total += (float) CostEntry::withoutGlobalScope(TenantScope::class)
                ->where('source_type', (new $class())->getMorphClass())
                ->whereIn('source_id', $ids)
                ->when($projectIds !== null, fn ($query) => $query->whereIn('project_id', $projectIds))
                ->sum('amount_net');
        }

        return round($total, 2);
    }

    /**
     * @return Collection<int, Model>
     */
    public static function linkedSources(ContractorOffer $offer): Collection
    {
        return collect(self::SOURCES)->flatMap(
            fn (string $class) => $class::withoutGlobalScope(TenantScope::class)->where('contractor_offer_id', $offer->id)->get()
        );
    }

    /**
     * Contract lines for a project's Cost Control Center: its share.
     */
    public static function forProject(Project $project): array
    {
        return ContractorOffer::query()
            ->where('status', ContractorOffer::STATUS_ACCEPTED)
            ->where(fn ($query) => $query->where('project_id', $project->id)
                ->when($project->project_group_id, fn ($query) => $query->orWhere('project_group_id', $project->project_group_id)))
            ->with('amendments')
            ->get()
            ->map(function (ContractorOffer $offer) use ($project) {
                try {
                    $share = self::amounts($offer)[(int) $project->id] ?? 0.0;
                } catch (RuntimeException) {
                    $share = 0.0;
                }
                $invoiced = self::invoiced($offer, [(int) $project->id]);

                return [
                    'id' => $offer->id,
                    'work' => $offer->work,
                    'contractor' => $offer->contractor_name,
                    'contracted' => round($share, 2),
                    'invoiced' => $invoiced,
                    'remaining' => round($share - $invoiced, 2),
                    'over' => $invoiced > $share + 0.01,
                ];
            })
            ->values()
            ->all();
    }

    public static function budgetDescription(ContractorOffer $offer): string
    {
        return 'Contract ' . $offer->contractor_name . ' – ' . $offer->work . ' (#' . $offer->id . ')';
    }

    public static function sameWork(string $a, string $b): bool
    {
        return self::normalize($a) === self::normalize($b);
    }

    public static function normalize(string $value): string
    {
        return mb_strtolower(trim(preg_replace('/\s+/', ' ', BudgetSpreadsheetImporter::normalize($value))));
    }

    /**
     * Lei per EUR for an offer on that date (BNR), or an error.
     */
    public static function rateFor(?string $date): float
    {
        $rate = EuroCost::rate($date ?: now()->toDateString());
        if ($rate === null) {
            throw new RuntimeException('Lipseste cursul BNR pentru data ofertei; ruleaza „php artisan rates:bnr” pe server.');
        }

        return $rate;
    }

    private static function writeBudget(ContractorOffer $offer, array $amounts, ?int $userId): void
    {
        $projects = Project::withoutGlobalScope(TenantScope::class)->whereIn('id', array_keys($amounts))->get()->keyBy('id');

        foreach ($amounts as $projectId => $amount) {
            $project = $projects[$projectId] ?? null;
            if (! $project) {
                continue;
            }

            $phaseId = self::ensurePhase($project, $offer->phaseName());
            BudgetLines::put($project, self::budgetDescription($offer), $phaseId, $offer->phaseName(), $offer->category, (float) $amount, $userId,
                'Contract ' . $offer->contractor_name . ' – ' . $offer->work . '.');
        }
    }

    private static function ensurePhase(Project $project, string $name): int
    {
        $existing = $project->phases()->get(['id', 'name'])->first(fn (ProjectPhase $phase) => self::normalize($phase->name) === self::normalize($name));
        if ($existing) {
            return (int) $existing->id;
        }

        return (int) ProjectPhase::create([
            'project_id' => $project->id,
            'name' => $name,
            'type' => 'custom',
            'status' => 'pending',
            'progress_pct' => 0,
            'order' => (int) $project->phases()->max('order') + 1,
        ])->id;
    }

    /**
     * Accepted contracts of the source's builder on the source's projects.
     *
     * @return Collection<int, ContractorOffer>
     */
    private static function candidates(Model $source): Collection
    {
        $cui = match (true) {
            $source instanceof MaterialInvoice => $source->supplier_cui,
            $source instanceof Expense => $source->payee_cui,
            default => null,
        };
        $contractorId = $source instanceof Document ? $source->contractor_id : null;
        if (! $cui && ! $contractorId) {
            return collect();
        }

        $projectIds = CostEntry::withoutGlobalScope(TenantScope::class)
            ->where('source_type', $source->getMorphClass())
            ->where('source_id', $source->getKey())
            ->distinct()
            ->pluck('project_id')->map(fn ($id) => (int) $id)->all();
        if ($projectIds === []) {
            return collect();
        }

        return ContractorOffer::withoutGlobalScope(TenantScope::class)
            ->where('tenant_id', $source->tenant_id)
            ->where('status', ContractorOffer::STATUS_ACCEPTED)
            ->when($cui, fn ($query) => $query->where('contractor_cui', $cui), fn ($query) => $query->where('contractor_id', $contractorId))
            ->get()
            ->filter(fn (ContractorOffer $offer) => array_intersect(self::projectIds($offer), $projectIds) !== [])
            ->values();
    }

    private static function isSource(Model $model): bool
    {
        return in_array($model::class, self::SOURCES, true);
    }
}

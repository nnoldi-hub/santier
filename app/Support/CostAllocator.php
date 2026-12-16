<?php

namespace App\Support;

use App\Models\AllocationKey;
use App\Models\CostAllocation;
use App\Models\CostAllocationLine;
use App\Models\CostEntry;
use App\Models\Document;
use App\Models\Expense;
use App\Models\MaterialInvoice;
use App\Models\Project;
use App\Models\ProjectPhase;
use App\Models\Scopes\TenantScope;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Splits a cost (material invoice, cost document, expense) between the
 * projects of a site with an allocation key. Amounts are split to the ban:
 * the last share takes the rounding difference, so the shares always add up
 * to the source amount.
 */
class CostAllocator
{
    /** Short names used in URLs and forms. */
    public const SOURCE_TYPES = [
        'material_invoice' => MaterialInvoice::class,
        'document' => Document::class,
        'expense' => Expense::class,
    ];

    /** Pick the phase from what the cost is: services and fees go on Documentation. */
    public const PHASE_AUTO = 'auto';

    public static function apply(Model $source, AllocationKey $key, ?int $userId = null, ?string $phaseKind = self::PHASE_AUTO): CostAllocation
    {
        if ($phaseKind === self::PHASE_AUTO) {
            $phaseKind = self::defaultPhaseKind($source);
        }

        self::assertSupported($source);

        $shares = $key->shares();
        if (count($shares) < 2) {
            throw new InvalidArgumentException('Cheia trebuie sa aiba cel putin doua santiere cu pondere mai mare ca zero.');
        }

        $tenantId = (int) $source->getAttribute('tenant_id');
        if ((int) $key->tenant_id !== $tenantId) {
            throw new InvalidArgumentException('Cheia nu apartine contului.');
        }

        $allocation = DB::transaction(function () use ($source, $key, $shares, $tenantId, $userId, $phaseKind) {
            $allocation = CostAllocation::withoutGlobalScope(TenantScope::class)->updateOrCreate(
                ['source_type' => $source->getMorphClass(), 'source_id' => $source->getKey()],
                ['tenant_id' => $tenantId, 'allocation_key_id' => $key->id, 'key_name' => $key->name, 'phase_kind' => $phaseKind, 'created_by' => $userId]
            );

            $allocation->lines()->delete();
            foreach ($shares as $projectId => $share) {
                CostAllocationLine::create([
                    'cost_allocation_id' => $allocation->id,
                    'project_id' => $projectId,
                    'share' => round($share, 10),
                ]);
            }

            return $allocation;
        });

        self::resync($source);

        // A builder's split invoice counts against its contract.
        if (in_array($source::class, ContractorOffers::SOURCES, true) && ! $source->contractor_offer_id) {
            ContractorOffers::autoLink($source);
        }

        return $allocation->load('lines');
    }

    /**
     * Moves the shares of a split cost on the documentation phase of each
     * project (or back on no phase).
     */
    public static function setPhaseKind(Model $source, ?string $phaseKind): void
    {
        CostAllocation::withoutGlobalScope(TenantScope::class)
            ->where('source_type', $source->getMorphClass())
            ->where('source_id', $source->getKey())
            ->update(['phase_kind' => $phaseKind]);

        self::resync($source);
    }

    /**
     * Services, fees and approvals are the cost of getting started.
     */
    public static function defaultPhaseKind(Model $source): ?string
    {
        $category = match (true) {
            $source instanceof MaterialInvoice => $source->costCategory(),
            $source instanceof Expense => $source->category ?: CostEntry::CATEGORY_OTHER,
            default => null,
        };

        return $category === CostEntry::CATEGORY_OTHER ? ProjectPhase::KIND_DOCUMENTATION : null;
    }

    /**
     * Phase of each project's share: only the documentation phase is used.
     *
     * @return array<int, int|null> project id => phase id
     */
    public static function phaseIds(CostAllocation $allocation): array
    {
        $projectIds = $allocation->lines->pluck('project_id')->map(fn ($id) => (int) $id)->all();
        $phases = match (true) {
            $allocation->phase_kind === ProjectPhase::KIND_DOCUMENTATION => ProjectPhase::documentationPhaseIds($projectIds),
            str_starts_with((string) $allocation->phase_kind, ContractorOffers::KIND_PREFIX) => ContractorOffers::phaseIdsForKind($allocation->phase_kind, $projectIds),
            default => [],
        };

        return collect($projectIds)->mapWithKeys(fn (int $id) => [$id => $phases[$id] ?? null])->all();
    }

    public static function clear(Model $source): void
    {
        CostAllocation::withoutGlobalScope(TenantScope::class)
            ->where('source_type', $source->getMorphClass())
            ->where('source_id', $source->getKey())
            ->delete();

        self::resync($source);
    }

    public static function for(Model $source): ?CostAllocation
    {
        return CostAllocation::withoutGlobalScope(TenantScope::class)
            ->where('source_type', $source->getMorphClass())
            ->where('source_id', $source->getKey())
            ->with('lines')
            ->first();
    }

    /**
     * @param  array<int|string, float>  $shares  key => share; order kept
     * @return array<int|string, float>  key => amount, adding up to $total
     */
    public static function amounts(float $total, array $shares): array
    {
        $amounts = [];
        $assigned = 0.0;
        $keys = array_keys($shares);
        $last = end($keys);

        foreach ($shares as $key => $share) {
            if ($key === $last) {
                $amounts[$key] = round($total - $assigned, 2);
                break;
            }

            $amount = round($total * (float) $share, 2);
            $amounts[$key] = $amount;
            $assigned += $amount;
        }

        return $amounts;
    }

    /**
     * Amount and VAT shares of an allocated source, line by line.
     *
     * @return array<int, array{project_id: int, share: float, amount: float, vat: ?float}>
     */
    public static function split(CostAllocation $allocation, float $net, ?float $vat): array
    {
        $lines = $allocation->lines->values();
        $shares = $lines->mapWithKeys(fn (CostAllocationLine $line, int $index) => [$index => (float) $line->share])->all();
        $amounts = self::amounts($net, $shares);
        $vats = $vat !== null ? self::amounts($vat, $shares) : [];

        return $lines->map(fn (CostAllocationLine $line, int $index) => [
            'project_id' => (int) $line->project_id,
            'share' => (float) $line->share,
            'amount' => $amounts[$index],
            'vat' => $vat !== null ? $vats[$index] : null,
        ])->all();
    }

    /**
     * What a project carries from allocated sources of one type, computed
     * from the sources (used to check the ledger).
     *
     * @param  callable(Model): (array{0: float, 1: string}|null)  $netAndCategory  null when the source does not count
     * @return array<string, float> category => amount
     */
    public static function allocatedToProject(Project $project, string $sourceClass, callable $netAndCategory, ?int $phaseId = null): array
    {
        $morph = (new $sourceClass())->getMorphClass();

        $allocations = CostAllocation::withoutGlobalScope(TenantScope::class)
            ->where('tenant_id', $project->tenant_id)
            ->where('source_type', $morph)
            ->whereHas('lines', fn ($query) => $query->where('project_id', $project->id))
            ->with('lines')
            ->get();

        $result = [];
        foreach ($allocations as $allocation) {
            $source = $sourceClass::withoutGlobalScope(TenantScope::class)->find($allocation->source_id);
            $counted = $source ? $netAndCategory($source) : null;
            if ($counted === null) {
                continue;
            }

            if ($phaseId !== null && (self::phaseIds($allocation)[(int) $project->id] ?? null) !== $phaseId) {
                continue;
            }

            [$net, $category] = $counted;
            foreach (self::split($allocation, $net, null) as $share) {
                if ($share['project_id'] === (int) $project->id) {
                    $result[$category] = ($result[$category] ?? 0) + $share['amount'];
                }
            }
        }

        return $result;
    }

    /**
     * @return array<int, int> ids of the allocated sources of one type
     */
    public static function allocatedSourceIds(int $tenantId, string $sourceClass): array
    {
        return CostAllocation::withoutGlobalScope(TenantScope::class)
            ->where('tenant_id', $tenantId)
            ->where('source_type', (new $sourceClass())->getMorphClass())
            ->pluck('source_id')
            ->map(fn ($id) => (int) $id)
            ->all();
    }

    public static function resolveSource(string $type, int $id): Model
    {
        $class = self::SOURCE_TYPES[$type] ?? null;
        if (! $class) {
            throw new InvalidArgumentException('Tip de cost necunoscut.');
        }

        return $class::query()->findOrFail($id);
    }

    public static function typeOf(Model $source): ?string
    {
        $type = array_search($source::class, self::SOURCE_TYPES, true);

        return $type === false ? null : $type;
    }

    private static function resync(Model $source): void
    {
        CostLedger::sync($source);

        // A shared invoice is not stock of any single hall.
        if ($source instanceof MaterialInvoice) {
            SiteStock::syncInvoice($source);
        }
    }

    private static function assertSupported(Model $source): void
    {
        if (self::typeOf($source) === null) {
            throw new InvalidArgumentException('Acest tip de cost nu se poate imparti.');
        }
    }
}

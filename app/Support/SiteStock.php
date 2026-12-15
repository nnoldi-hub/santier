<?php

namespace App\Support;

use App\Models\Material;
use App\Models\MaterialInvoice;
use App\Models\MaterialInvoiceLine;
use App\Models\Project;
use App\Models\ProjectPhase;
use App\Models\Scopes\TenantScope;
use App\Models\SiteStockMovement;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;

/**
 * Material stock per site.
 *
 * Receipts come from the lines of the material invoices that have a
 * material (e-Factura import); consumption is entered per phase (bon de
 * consum); returns and transfers between sites are entered by hand.
 * Quantities are kept per material and unit: an invoice in "km" and one in
 * "m" stay on separate rows rather than being added up wrongly.
 *
 * Value: the weighted average price of what entered the site.
 */
class SiteStock
{
    // ---------------------------------------------------------------
    // Receipts from invoice lines
    // ---------------------------------------------------------------

    public static function syncInvoice(MaterialInvoice $invoice): void
    {
        MaterialInvoiceLine::withoutGlobalScope(TenantScope::class)
            ->where('material_invoice_id', $invoice->id)
            ->get()
            ->each(fn (MaterialInvoiceLine $line) => self::syncLine($line, $invoice));
    }

    /**
     * Hard-deleted invoices remove their lines at database level, without
     * model events: their receipts go here.
     */
    public static function removeInvoice(MaterialInvoice $invoice): void
    {
        $lineIds = MaterialInvoiceLine::withoutGlobalScope(TenantScope::class)
            ->where('material_invoice_id', $invoice->id)
            ->pluck('id');

        self::receiptsFor($lineIds->all())->delete();
    }

    public static function syncLine(MaterialInvoiceLine $line, ?MaterialInvoice $invoice = null): void
    {
        $invoice ??= MaterialInvoice::withoutGlobalScope(TenantScope::class)->withTrashed()->find($line->material_invoice_id);

        $eligible = $invoice
            && ! $invoice->trashed()
            && $invoice->payment_status !== 'cancelled'
            && $invoice->project_id
            // A services invoice brings nothing to the site's stock.
            && $invoice->costCategory() === 'materials'
            && $line->material_id
            && (float) $line->quantity != 0.0
            // A cost shared between halls is not stock of any one of them.
            && CostAllocator::for($invoice) === null;

        if (! $eligible) {
            self::receiptsFor([$line->id])->delete();

            return;
        }

        $quantity = (float) $line->quantity;
        $amount = $line->amount_net !== null ? (float) $line->amount_net : $quantity * (float) $line->unit_price;

        SiteStockMovement::withoutGlobalScope(TenantScope::class)->updateOrCreate(
            ['source_type' => (new MaterialInvoiceLine())->getMorphClass(), 'source_id' => $line->id],
            [
                'tenant_id' => $invoice->tenant_id,
                'project_id' => $invoice->project_id,
                'phase_id' => $invoice->phase_id,
                'material_id' => $line->material_id,
                'unit' => self::normalizeUnit($line->unit),
                'type' => SiteStockMovement::TYPE_RECEIPT,
                'quantity' => $quantity,
                'unit_price' => $quantity != 0.0 ? round(abs($amount / $quantity), 4) : null,
                'amount_net' => round($amount, 2),
                'moved_on' => $invoice->issue_date ?? $invoice->created_at ?? now(),
                'notes' => 'Factura ' . ($invoice->invoice_no ?: '#' . $invoice->id) . ($invoice->supplier_name ? ' - ' . $invoice->supplier_name : ''),
            ]
        );
    }

    public static function removeLine(MaterialInvoiceLine $line): void
    {
        self::receiptsFor([$line->id])->delete();
    }

    /**
     * Rebuilds every receipt from the invoice lines.
     *
     * @return array{written: int, removed: int}
     */
    public static function rebuildReceipts(?int $tenantId = null): array
    {
        $written = 0;
        $seen = [];

        MaterialInvoiceLine::withoutGlobalScope(TenantScope::class)
            ->when($tenantId, fn ($query) => $query->where('tenant_id', $tenantId))
            ->orderBy('id')
            ->chunkById(500, function ($lines) use (&$written, &$seen) {
                foreach ($lines as $line) {
                    self::syncLine($line);
                    $seen[$line->id] = true;
                    $written++;
                }
            });

        $removed = 0;
        SiteStockMovement::withoutGlobalScope(TenantScope::class)
            ->where('type', SiteStockMovement::TYPE_RECEIPT)
            ->when($tenantId, fn ($query) => $query->where('tenant_id', $tenantId))
            ->get(['id', 'source_id'])
            ->each(function (SiteStockMovement $movement) use (&$removed, $seen) {
                if (! isset($seen[$movement->source_id])) {
                    $movement->delete();
                    $removed++;
                }
            });

        return ['written' => $written, 'removed' => $removed];
    }

    // ---------------------------------------------------------------
    // Movements entered by hand
    // ---------------------------------------------------------------

    /**
     * Bon de consum: what was put into the works on one phase.
     *
     * @param  array<int, array{material_id: int, unit: ?string, quantity: float}>  $rows
     * @return Collection<int, SiteStockMovement>
     */
    public static function consume(Project $project, ProjectPhase $phase, string $date, array $rows, ?string $notes, ?int $userId): Collection
    {
        if ((int) $phase->project_id !== (int) $project->id) {
            throw new InvalidArgumentException('Etapa nu apartine proiectului.');
        }

        return DB::transaction(fn () => collect($rows)->map(function (array $row) use ($project, $phase, $date, $notes, $userId) {
            $unit = self::normalizeUnit($row['unit'] ?? null);
            $quantity = abs((float) $row['quantity']);
            $price = self::averagePrice($project, (int) $row['material_id'], $unit);

            return SiteStockMovement::query()->create([
                'tenant_id' => $project->tenant_id,
                'project_id' => $project->id,
                'phase_id' => $phase->id,
                'material_id' => (int) $row['material_id'],
                'unit' => $unit,
                'type' => SiteStockMovement::TYPE_CONSUMPTION,
                'quantity' => -$quantity,
                'unit_price' => $price,
                'amount_net' => $price !== null ? -round($quantity * $price, 2) : 0,
                'moved_on' => $date,
                'notes' => $notes,
                'created_by' => $userId,
            ]);
        }));
    }

    public static function returnMaterial(Project $project, int $materialId, ?string $unit, float $quantity, string $date, ?string $notes, ?int $userId): SiteStockMovement
    {
        $unit = self::normalizeUnit($unit);
        $quantity = abs($quantity);
        $price = self::averagePrice($project, $materialId, $unit);

        return SiteStockMovement::query()->create([
            'tenant_id' => $project->tenant_id,
            'project_id' => $project->id,
            'material_id' => $materialId,
            'unit' => $unit,
            'type' => SiteStockMovement::TYPE_RETURN,
            'quantity' => -$quantity,
            'unit_price' => $price,
            'amount_net' => $price !== null ? -round($quantity * $price, 2) : 0,
            'moved_on' => $date,
            'notes' => $notes,
            'created_by' => $userId,
        ]);
    }

    /**
     * Moves material, and its cost, to another site of the same account.
     *
     * @return array{0: SiteStockMovement, 1: SiteStockMovement}
     */
    public static function transfer(Project $from, Project $to, int $materialId, ?string $unit, float $quantity, string $date, ?string $notes, ?int $userId): array
    {
        if ((int) $from->id === (int) $to->id || (int) $from->tenant_id !== (int) $to->tenant_id) {
            throw new InvalidArgumentException('Transferul se face catre alt santier al aceluiasi cont.');
        }

        $unit = self::normalizeUnit($unit);
        $quantity = abs($quantity);
        $price = self::averagePrice($from, $materialId, $unit);
        $amount = $price !== null ? round($quantity * $price, 2) : 0;
        $group = (string) Str::uuid();

        return DB::transaction(function () use ($from, $to, $materialId, $unit, $quantity, $price, $amount, $group, $date, $notes, $userId) {
            $base = [
                'tenant_id' => $from->tenant_id,
                'material_id' => $materialId,
                'unit' => $unit,
                'unit_price' => $price,
                'moved_on' => $date,
                'transfer_group' => $group,
                'notes' => $notes,
                'created_by' => $userId,
            ];

            $out = SiteStockMovement::query()->create($base + [
                'project_id' => $from->id,
                'type' => SiteStockMovement::TYPE_TRANSFER_OUT,
                'quantity' => -$quantity,
                'amount_net' => -$amount,
                'counterpart_project_id' => $to->id,
            ]);

            $in = SiteStockMovement::query()->create($base + [
                'project_id' => $to->id,
                'type' => SiteStockMovement::TYPE_TRANSFER_IN,
                'quantity' => $quantity,
                'amount_net' => $amount,
                'counterpart_project_id' => $from->id,
            ]);

            return [$out, $in];
        });
    }

    /**
     * Deletes a movement entered by hand (both sides of a transfer).
     */
    public static function deleteMovement(SiteStockMovement $movement): void
    {
        if ($movement->isAutomatic()) {
            throw new InvalidArgumentException('Intrarile din facturi se modifica din factura.');
        }

        DB::transaction(function () use ($movement) {
            if ($movement->transfer_group) {
                SiteStockMovement::withoutGlobalScope(TenantScope::class)
                    ->where('tenant_id', $movement->tenant_id)
                    ->where('transfer_group', $movement->transfer_group)
                    ->get()
                    ->each->delete();

                return;
            }

            $movement->delete();
        });
    }

    // ---------------------------------------------------------------
    // Reading
    // ---------------------------------------------------------------

    /**
     * Weighted average price of what entered the site (receipts and
     * transfers in); the material's catalogue price when nothing did.
     */
    public static function averagePrice(Project $project, int $materialId, string $unit): ?float
    {
        $in = SiteStockMovement::query()
            ->where('tenant_id', $project->tenant_id)
            ->where('project_id', $project->id)
            ->where('material_id', $materialId)
            ->where('unit', $unit)
            ->whereIn('type', [SiteStockMovement::TYPE_RECEIPT, SiteStockMovement::TYPE_TRANSFER_IN])
            ->selectRaw('SUM(quantity) as qty, SUM(amount_net) as amount')
            ->first();

        if ($in && (float) $in->qty > 0) {
            return round((float) $in->amount / (float) $in->qty, 4);
        }

        $catalogue = Material::query()->whereKey($materialId)->value('unit_price');

        return $catalogue !== null ? (float) $catalogue : null;
    }

    /**
     * Stock rows per material and unit.
     *
     * @return array<int, array<string, mixed>>
     */
    public static function rows(Project $project): array
    {
        $movements = SiteStockMovement::query()
            ->where('tenant_id', $project->tenant_id)
            ->where('project_id', $project->id)
            ->with('material:id,name,code,unit,unit_price')
            ->get();

        return $movements
            ->groupBy(fn (SiteStockMovement $movement) => $movement->material_id . '|' . $movement->unit)
            ->map(function (Collection $group) {
                $first = $group->first();
                $sum = fn (string $type, string $field = 'quantity') => (float) $group->where('type', $type)->sum($field);

                $inQty = $sum(SiteStockMovement::TYPE_RECEIPT) + $sum(SiteStockMovement::TYPE_TRANSFER_IN);
                $inAmount = $sum(SiteStockMovement::TYPE_RECEIPT, 'amount_net') + $sum(SiteStockMovement::TYPE_TRANSFER_IN, 'amount_net');
                $average = $inQty > 0 ? $inAmount / $inQty : ($first->material?->unit_price !== null ? (float) $first->material->unit_price : null);
                $onSite = (float) $group->sum('quantity');

                return [
                    'material_id' => (int) $first->material_id,
                    'material' => $first->material?->name ?? ('#' . $first->material_id),
                    'code' => $first->material?->code,
                    'unit' => $first->unit,
                    'catalogue_unit' => $first->material?->unit,
                    'received' => round($sum(SiteStockMovement::TYPE_RECEIPT), 3),
                    'transferred_in' => round($sum(SiteStockMovement::TYPE_TRANSFER_IN), 3),
                    'consumed' => round(-$sum(SiteStockMovement::TYPE_CONSUMPTION), 3),
                    'returned' => round(-$sum(SiteStockMovement::TYPE_RETURN), 3),
                    'transferred_out' => round(-$sum(SiteStockMovement::TYPE_TRANSFER_OUT), 3),
                    'on_site' => round($onSite, 3),
                    'average_price' => $average !== null ? round($average, 4) : null,
                    'received_value' => round($inAmount, 2),
                    'consumed_value' => round(-$sum(SiteStockMovement::TYPE_CONSUMPTION, 'amount_net'), 2),
                    'on_site_value' => $average !== null ? round($onSite * $average, 2) : null,
                    // More consumed than received: an invoice is probably missing.
                    'negative' => $onSite < -0.0005,
                ];
            })
            ->sortBy('material')
            ->values()
            ->all();
    }

    /**
     * @return array{received_value: float, consumed_value: float, on_site_value: float, returned_value: float, transferred_out_value: float, transferred_in_value: float, negative_count: int, has_movements: bool}
     */
    public static function summary(Project $project, ?array $rows = null): array
    {
        $rows ??= self::rows($project);
        $movements = SiteStockMovement::query()
            ->where('tenant_id', $project->tenant_id)
            ->where('project_id', $project->id)
            ->selectRaw('type, SUM(amount_net) as amount')
            ->groupBy('type')
            ->pluck('amount', 'type');

        return [
            'received_value' => round((float) ($movements[SiteStockMovement::TYPE_RECEIPT] ?? 0), 2),
            'consumed_value' => round(-(float) ($movements[SiteStockMovement::TYPE_CONSUMPTION] ?? 0), 2),
            'returned_value' => round(-(float) ($movements[SiteStockMovement::TYPE_RETURN] ?? 0), 2),
            'transferred_out_value' => round(-(float) ($movements[SiteStockMovement::TYPE_TRANSFER_OUT] ?? 0), 2),
            'transferred_in_value' => round((float) ($movements[SiteStockMovement::TYPE_TRANSFER_IN] ?? 0), 2),
            'on_site_value' => round((float) collect($rows)->sum(fn (array $row) => max(0, (float) ($row['on_site_value'] ?? 0))), 2),
            'negative_count' => collect($rows)->where('negative', true)->count(),
            'has_movements' => $rows !== [],
        ];
    }

    /**
     * Value of the materials consumed per phase.
     *
     * @return array<int, float>
     */
    public static function consumedByPhase(Project $project): array
    {
        return SiteStockMovement::query()
            ->where('tenant_id', $project->tenant_id)
            ->where('project_id', $project->id)
            ->where('type', SiteStockMovement::TYPE_CONSUMPTION)
            ->whereNotNull('phase_id')
            ->selectRaw('phase_id, SUM(amount_net) as amount')
            ->groupBy('phase_id')
            ->pluck('amount', 'phase_id')
            ->map(fn ($amount) => round(-(float) $amount, 2))
            ->all();
    }

    public static function normalizeUnit(?string $unit): string
    {
        return mb_strtolower(trim((string) $unit));
    }

    private static function receiptsFor(array $lineIds)
    {
        return SiteStockMovement::withoutGlobalScope(TenantScope::class)
            ->where('type', SiteStockMovement::TYPE_RECEIPT)
            ->where('source_type', (new MaterialInvoiceLine())->getMorphClass())
            ->whereIn('source_id', $lineIds);
    }
}

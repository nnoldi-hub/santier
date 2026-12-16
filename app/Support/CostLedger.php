<?php

namespace App\Support;

use App\Models\CostEntry;
use App\Models\Document;
use App\Models\Expense;
use App\Models\MaterialInvoice;
use App\Models\Scopes\TenantScope;
use App\Models\SiteStaffPlan;
use App\Models\SiteStaffTimeEntry;
use App\Models\SiteStockMovement;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

/**
 * Keeps the cost ledger (cost_entries) in step with the records that carry
 * actual costs. The rules for what counts as a cost, and for how much, are
 * the same ones ProjectCostCalculator always used:
 *
 * - material invoice: net amount, unless cancelled;
 * - document: only invoices (ProjectCostCalculator::COST_DOCUMENT_TYPES),
 *   net of VAT, unless cancelled;
 * - timesheet entry: hours x the staff plan's hourly rate;
 * - stock transfer between sites: the material's value leaves one project
 *   and enters the other (receipts and consumption do not change the cost:
 *   the invoice already counts).
 */
class CostLedger
{
    public static function sync(Model $source): void
    {
        match (true) {
            $source instanceof MaterialInvoice => self::syncMaterialInvoice($source),
            $source instanceof Document => self::syncDocument($source),
            $source instanceof SiteStaffTimeEntry => self::syncTimeEntry($source),
            $source instanceof SiteStaffPlan => self::syncStaffPlan($source),
            $source instanceof SiteStockMovement => self::syncStockMovement($source),
            $source instanceof Expense => self::syncExpense($source),
            default => null,
        };
    }

    public static function syncMaterialInvoice(MaterialInvoice $invoice): void
    {
        if ($invoice->trashed() || $invoice->payment_status === 'cancelled' || ! $invoice->project_id) {
            self::remove($invoice);

            return;
        }

        $net = ProjectCostCalculator::materialInvoiceNetAmount($invoice);

        self::write($invoice, [
            'project_id' => $invoice->project_id,
            'phase_id' => $invoice->phase_id,
            'category' => $invoice->costCategory(),
            'amount_net' => $net,
            'vat_amount' => $invoice->amount_vat !== null ? (float) $invoice->amount_vat : null,
            'incurred_on' => $invoice->issue_date,
            'contractor_id' => null,
            'description' => trim(MaterialInvoice::$costCategoryDocumentLabels[$invoice->costCategory()] . ' ' . ($invoice->invoice_no ?? '')),
        ]);
    }

    public static function syncStockMovement(SiteStockMovement $movement): void
    {
        if (! in_array($movement->type, SiteStockMovement::TRANSFER_TYPES, true)) {
            self::remove($movement);

            return;
        }

        $out = $movement->type === SiteStockMovement::TYPE_TRANSFER_OUT;

        self::write($movement, [
            'project_id' => $movement->project_id,
            'phase_id' => $movement->phase_id,
            'category' => CostEntry::CATEGORY_MATERIALS,
            'amount_net' => (float) $movement->amount_net,
            'vat_amount' => null,
            'incurred_on' => $movement->moved_on,
            'contractor_id' => null,
            'description' => ($out ? 'Transfer material catre alt santier' : 'Transfer material de la alt santier'),
        ]);
    }

    public static function syncExpense(Expense $expense): void
    {
        $allocated = CostAllocator::for($expense) !== null;

        if (! $expense->project_id && ! $allocated) {
            self::remove($expense);

            return;
        }

        self::write($expense, [
            'project_id' => $expense->project_id,
            'phase_id' => $expense->phase_id,
            'category' => $expense->category ?: CostEntry::CATEGORY_OTHER,
            'amount_net' => (float) $expense->amount_net,
            'vat_amount' => $expense->amount_vat !== null ? (float) $expense->amount_vat : null,
            'incurred_on' => $expense->incurred_on,
            'contractor_id' => null,
            'description' => $expense->description,
        ]);
    }

    public static function syncDocument(Document $document): void
    {
        $isCost = in_array($document->type, ProjectCostCalculator::COST_DOCUMENT_TYPES, true);

        if ($document->trashed() || ! $isCost || $document->payment_status === 'cancelled' || ! $document->project_id) {
            self::remove($document);

            return;
        }

        $net = ProjectCostCalculator::documentNetAmount($document);

        self::write($document, [
            'project_id' => $document->project_id,
            'phase_id' => $document->stage_id,
            'category' => CostEntry::CATEGORY_SUBCONTRACTORS,
            'amount_net' => $net,
            'vat_amount' => round((float) $document->amount - $net, 2),
            'incurred_on' => $document->issued_at,
            'contractor_id' => $document->contractor_id,
            'description' => $document->title,
        ]);
    }

    public static function syncTimeEntry(SiteStaffTimeEntry $entry): void
    {
        $plan = SiteStaffPlan::withoutGlobalScope(TenantScope::class)->find($entry->staff_plan_id);

        if (! $plan || ! $entry->project_id) {
            self::remove($entry);

            return;
        }

        self::write($entry, [
            'project_id' => $entry->project_id,
            'phase_id' => $plan->phase_id,
            'category' => CostEntry::CATEGORY_LABOR,
            'amount_net' => round((float) $entry->hours_worked * (float) ($plan->hourly_rate ?? 0), 2),
            'vat_amount' => null,
            'incurred_on' => $entry->entry_date,
            'contractor_id' => $plan->contractor_id,
            'description' => 'Pontaj ' . ($plan->specialty ?: 'personal'),
        ]);
    }

    /**
     * A staff plan's hourly rate or phase changes the value or placement of
     * every timesheet entry recorded on it.
     */
    public static function syncStaffPlan(SiteStaffPlan $plan): void
    {
        SiteStaffTimeEntry::withoutGlobalScope(TenantScope::class)
            ->where('staff_plan_id', $plan->id)
            ->get()
            ->each(fn (SiteStaffTimeEntry $entry) => self::syncTimeEntry($entry));
    }

    /**
     * Deleting a staff plan deletes its timesheet entries at database level
     * (foreign key cascade), without model events, so their ledger rows are
     * removed here.
     */
    public static function removeStaffPlanEntries(SiteStaffPlan $plan): void
    {
        $entryIds = SiteStaffTimeEntry::withoutGlobalScope(TenantScope::class)
            ->where('staff_plan_id', $plan->id)
            ->pluck('id');

        if ($entryIds->isEmpty()) {
            return;
        }

        CostEntry::withoutGlobalScope(TenantScope::class)
            ->where('source_type', (new SiteStaffTimeEntry())->getMorphClass())
            ->whereIn('source_id', $entryIds)
            ->delete();
    }

    public static function remove(Model $source): void
    {
        CostEntry::withoutGlobalScope(TenantScope::class)
            ->where('source_type', $source->getMorphClass())
            ->where('source_id', $source->getKey())
            ->delete();
    }

    /**
     * Rebuilds the ledger from the source records: writes or corrects every
     * row and removes rows whose source no longer counts as a cost. Safe to
     * run at any time; it only ever converges on the source data.
     *
     * @return array{written: int, removed: int}
     */
    public static function rebuild(?int $tenantId = null): array
    {
        $written = 0;
        $seen = [];

        $sources = [
            MaterialInvoice::class => fn () => MaterialInvoice::withoutGlobalScope(TenantScope::class)->withTrashed(),
            Document::class => fn () => Document::withoutGlobalScope(TenantScope::class)->withTrashed()->whereIn('type', ProjectCostCalculator::COST_DOCUMENT_TYPES),
            SiteStaffTimeEntry::class => fn () => SiteStaffTimeEntry::withoutGlobalScope(TenantScope::class),
            SiteStockMovement::class => fn () => SiteStockMovement::withoutGlobalScope(TenantScope::class)->whereIn('type', SiteStockMovement::TRANSFER_TYPES),
            Expense::class => fn () => Expense::withoutGlobalScope(TenantScope::class),
        ];

        foreach ($sources as $class => $queryFactory) {
            $morph = (new $class())->getMorphClass();

            $queryFactory()
                ->when($tenantId, fn ($query) => $query->where('tenant_id', $tenantId))
                ->orderBy('id')
                ->chunkById(500, function ($records) use (&$written, &$seen, $morph) {
                    foreach ($records as $record) {
                        self::sync($record);
                        $seen[$morph][$record->getKey()] = true;
                        $written++;
                    }
                });
        }

        // Rows whose source record is gone (deleted outside the app's models).
        $removed = 0;
        CostEntry::withoutGlobalScope(TenantScope::class)
            ->when($tenantId, fn ($query) => $query->where('tenant_id', $tenantId))
            ->orderBy('id')
            ->chunkById(500, function ($entries) use (&$removed, $seen) {
                foreach ($entries as $entry) {
                    if (! isset($seen[$entry->source_type][$entry->source_id])) {
                        $entry->delete();
                        $removed++;
                    }
                }
            });

        return ['written' => $written, 'removed' => $removed];
    }

    /**
     * One row for a cost on one project; one row per share for a cost split
     * between projects (split_no 1..n), on no phase or on each project's
     * documentation phase.
     */
    private static function write(Model $source, array $attributes): void
    {
        $base = ['source_type' => $source->getMorphClass(), 'source_id' => $source->getKey()];
        $tenant = ['tenant_id' => $source->getAttribute('tenant_id')];
        $allocation = CostAllocator::typeOf($source) !== null ? CostAllocator::for($source) : null;

        if ($allocation === null || $allocation->lines->isEmpty()) {
            if (empty($attributes['project_id'])) {
                self::remove($source);

                return;
            }

            CostEntry::withoutGlobalScope(TenantScope::class)->updateOrCreate(
                $base + ['split_no' => 0],
                array_merge($attributes, $tenant)
            );
            CostEntry::withoutGlobalScope(TenantScope::class)->where($base)->where('split_no', '>', 0)->delete();

            return;
        }

        $shares = CostAllocator::split($allocation, (float) $attributes['amount_net'], isset($attributes['vat_amount']) ? (float) $attributes['vat_amount'] : null);
        $phaseIds = CostAllocator::phaseIds($allocation);

        DB::transaction(function () use ($base, $tenant, $attributes, $shares, $allocation, $phaseIds) {
            CostEntry::withoutGlobalScope(TenantScope::class)->where($base)->delete();

            foreach ($shares as $index => $share) {
                $percent = rtrim(rtrim(number_format($share['share'] * 100, 2, ',', ''), '0'), ',');

                CostEntry::withoutGlobalScope(TenantScope::class)->create(array_merge($attributes, $tenant, $base, [
                    'split_no' => $index + 1,
                    'project_id' => $share['project_id'],
                    'phase_id' => $phaseIds[$share['project_id']] ?? null,
                    'amount_net' => $share['amount'],
                    'vat_amount' => $share['vat'],
                    'description' => mb_substr(trim(($attributes['description'] ?? 'Cost') . ' · cota ' . $percent . '% (' . $allocation->key_name . ')'), 0, 255),
                ]));
            }
        });
    }
}

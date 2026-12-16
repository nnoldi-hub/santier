<?php

namespace App\Support\EFactura;

use App\Models\MaterialInvoice;
use App\Models\Scopes\TenantScope;
use App\Models\Supplier;
use App\Models\TenantCompany;
use Illuminate\Support\Facades\DB;

/**
 * Turns a parsed e-Factura into a material invoice with lines. The cost
 * ledger picks it up through the invoice's observer, like any other invoice.
 */
class EFacturaImporter
{
    /**
     * Existing invoice with the same supplier CUI and number, if any.
     */
    public static function findDuplicate(int $tenantId, array $parsed): ?MaterialInvoice
    {
        $cui = $parsed['supplier']['cui'] ?? null;
        if ($cui === null) {
            return null;
        }

        return MaterialInvoice::withoutGlobalScope(TenantScope::class)
            ->withTrashed()
            ->where('tenant_id', $tenantId)
            ->where('supplier_cui', $cui)
            ->where('invoice_no', $parsed['invoice_no'])
            ->first();
    }

    /**
     * Checks that stop an import; returned as messages for the user.
     *
     * @return array<int, string>
     */
    public static function blockingProblems(int $tenantId, array $parsed): array
    {
        $problems = [];

        if (($parsed['currency'] ?? 'RON') !== 'RON') {
            $problems[] = 'Factura este in ' . $parsed['currency'] . '. Deocamdata se pot importa doar facturi in RON.';
        }

        if (empty($parsed['supplier']['cui'])) {
            $problems[] = 'Factura nu are CUI-ul furnizorului.';
        }

        if (empty($parsed['issue_date'])) {
            $problems[] = 'Factura nu are data emiterii.';
        }

        $ownCuis = TenantCompany::cuisForTenant($tenantId);
        $customerCui = $parsed['customer']['cui'] ?? null;
        if ($ownCuis !== [] && ! in_array($customerCui, $ownCuis, true)) {
            $problems[] = 'Factura este emisa catre ' . ($parsed['customer']['name'] ?: 'alta firma')
                . ' (CUI ' . ($customerCui ?: 'necunoscut') . '), nu catre firmele contului tau ('
                . implode(', ', $ownCuis) . '). Verifica fisierul sau adauga firma in Cont > Firme si CUI.';
        }

        if ($duplicate = self::findDuplicate($tenantId, $parsed)) {
            $problems[] = 'Factura ' . $parsed['invoice_no'] . ' de la acest furnizor este deja inregistrata (#' . $duplicate->id . ($duplicate->trashed() ? ', stearsa' : '') . ').';
        }

        return $problems;
    }

    /**
     * Things the user should know that do not stop the import.
     *
     * @return array<int, string>
     */
    public static function warnings(int $tenantId, array $parsed): array
    {
        if (TenantCompany::cuisForTenant($tenantId) === []) {
            return ['Nu ai trecut inca CUI-ul firmei tale in Cont > Firme si CUI, asa ca nu putem verifica daca factura iti este adresata.'];
        }

        return [];
    }

    /**
     * @param  array{project_id: int, phase_id: ?int, payment_status: string, line_materials: array<int|string, int|null>}  $choices
     */
    public static function import(int $tenantId, array $parsed, array $choices, string $storedPath): MaterialInvoice
    {
        $problems = self::blockingProblems($tenantId, $parsed);
        if ($problems !== []) {
            throw new EFacturaParseException(implode(' ', $problems));
        }

        return DB::transaction(function () use ($tenantId, $parsed, $choices, $storedPath): MaterialInvoice {
            $supplier = self::findOrCreateSupplier($tenantId, $parsed['supplier']);
            $lineMaterials = $choices['line_materials'] ?? [];

            $firstMaterialId = collect($parsed['lines'])
                ->map(fn ($line) => $lineMaterials[$line['line_no']] ?? null)
                ->filter()
                ->first();

            $label = $parsed['document_type'] === 'credit_note' ? 'Nota de credit' : 'Factura';

            $invoice = MaterialInvoice::create([
                'tenant_id' => $tenantId,
                'project_id' => $choices['project_id'],
                // Services and fees with no phase chosen: Documentation, if the project has it.
                'phase_id' => $choices['phase_id'] ?? (($choices['cost_category'] ?? 'materials') === 'other'
                    ? (\App\Models\ProjectPhase::documentationPhaseIds([(int) $choices['project_id']])[(int) $choices['project_id']] ?? null)
                    : null),
                'material_id' => $firstMaterialId,
                'supplier_id' => $supplier->id,
                'supplier_name' => $supplier->name,
                'supplier_cui' => $parsed['supplier']['cui'],
                'invoice_no' => $parsed['invoice_no'],
                'issue_date' => $parsed['issue_date'],
                'due_date' => $parsed['due_date'],
                'amount_net' => $parsed['totals']['net'],
                'amount_vat' => $parsed['totals']['vat'],
                'amount_total' => $parsed['totals']['total'],
                'currency' => $parsed['currency'],
                'payment_status' => $choices['payment_status'],
                'cost_category' => array_key_exists($choices['cost_category'] ?? '', MaterialInvoice::$costCategoryLabels) ? $choices['cost_category'] : 'materials',
                'source' => MaterialInvoice::SOURCE_EFACTURA_XML,
                'original_file_path' => $storedPath,
                'notes' => $label . ' importata din e-Factura (' . count($parsed['lines']) . ' linii).',
            ]);

            foreach ($parsed['lines'] as $line) {
                $materialId = $lineMaterials[$line['line_no']] ?? null;
                $materialId = $materialId ? (int) $materialId : null;

                $invoice->lines()->create([
                    'tenant_id' => $tenantId,
                    'material_id' => $materialId,
                    'line_no' => $line['line_no'],
                    'supplier_code' => $line['supplier_code'],
                    'description' => $line['description'],
                    'quantity' => $line['quantity'],
                    'unit' => $line['unit'],
                    'unit_price' => $line['unit_price'],
                    'amount_net' => $line['amount_net'],
                    'vat_pct' => $line['vat_pct'],
                ]);

                if ($materialId) {
                    SupplierProductMatcher::confirm($tenantId, $parsed['supplier']['cui'], $line['supplier_code'], $line['description'], $materialId);
                }
            }

            return $invoice;
        });
    }

    private static function findOrCreateSupplier(int $tenantId, array $party): Supplier
    {
        $supplier = Supplier::query()
            ->where('tenant_id', $tenantId)
            ->where('cui', $party['cui'])
            ->first();

        if ($supplier) {
            return $supplier;
        }

        return Supplier::create([
            'tenant_id' => $tenantId,
            'name' => $party['name'] ?: ('Furnizor CUI ' . $party['cui']),
            'cui' => $party['cui'],
            'active' => true,
            'notes' => 'Creat automat la importul e-Factura.',
        ]);
    }
}

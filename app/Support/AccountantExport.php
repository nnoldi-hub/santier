<?php

namespace App\Support;

use App\Models\Document;
use App\Models\Expense;
use App\Models\MaterialInvoice;
use App\Models\TenantCompany;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Style\Fill;

/**
 * Export pentru contabil: the cost documents of a period with the site
 * (cost centre) and phase they were put on, so the accountant books them
 * without asking. Generic Excel layout; a format for a specific accounting
 * program can be added on top of rows().
 */
class AccountantExport
{
    public const COLUMNS = [
        'Data', 'Tip document', 'Numar', 'Furnizor', 'CUI furnizor',
        'Valoare fara TVA', 'TVA', 'Total', 'Moneda',
        'Santier (centru de cost)', 'Cod centru cost', 'Etapa', 'Categorie', 'Status plata', 'Sursa', 'Repartizare', 'ID Modulia',
        'Curs BNR EUR', 'Valoare EUR fara TVA',
    ];

    private const CATEGORY_NAMES = [
        'materials' => 'Materiale',
        'labor' => 'Manopera',
        'subcontractors' => 'Subcontractori',
        'equipment' => 'Utilaje',
        'other' => 'Alte costuri',
    ];

    /**
     * @return Collection<int, array<string, mixed>>
     */
    public static function rows(int $tenantId, Carbon $from, Carbon $to): Collection
    {
        $invoices = MaterialInvoice::query()
            ->where('tenant_id', $tenantId)
            ->whereBetween('issue_date', [$from->toDateString(), $to->toDateString()])
            ->where(fn ($query) => $query->whereNull('payment_status')->orWhere('payment_status', '!=', 'cancelled'))
            ->with(['project:id,name,cost_center_code', 'phase:id,name'])
            ->get()
            ->flatMap(function (MaterialInvoice $invoice) {
                $net = ProjectCostCalculator::materialInvoiceNetAmount($invoice);
                $credit = $net < 0;

                $row = [
                    'date' => $invoice->issue_date?->format('Y-m-d'),
                    'type' => $credit
                        ? 'Storno ' . mb_strtolower(self::CATEGORY_NAMES[$invoice->costCategory()] ?? 'materiale')
                        : (MaterialInvoice::$costCategoryDocumentLabels[$invoice->costCategory()] ?? 'Factura materiale'),
                    'number' => $invoice->invoice_no,
                    'supplier' => $invoice->supplier_name,
                    'supplier_cui' => $invoice->supplier_cui,
                    'net' => round($net, 2),
                    'vat' => $invoice->amount_vat !== null ? round((float) $invoice->amount_vat, 2) : null,
                    'total' => $invoice->amount_total !== null ? round((float) $invoice->amount_total, 2) : null,
                    'currency' => $invoice->currency ?: 'RON',
                    'project' => $invoice->project?->name,
                    'project_code' => $invoice->project?->cost_center_code,
                    'phase' => $invoice->phase?->name,
                    'category' => self::CATEGORY_NAMES[$invoice->costCategory()] ?? 'Materiale',
                    'payment' => MaterialInvoice::$paymentStatusLabels[$invoice->payment_status] ?? $invoice->payment_status,
                    'source' => $invoice->source === MaterialInvoice::SOURCE_EFACTURA_XML ? 'e-Factura' : 'Introdusa manual',
                    'allocation' => '',
                    'id' => 'MI-' . $invoice->id,
                ];

                return self::splitRows($invoice, $row);
            });

        $documents = Document::query()
            ->where('tenant_id', $tenantId)
            ->whereIn('type', ProjectCostCalculator::COST_DOCUMENT_TYPES)
            ->whereBetween('issued_at', [$from->toDateString(), $to->toDateString()])
            ->with(['project:id,name,cost_center_code', 'stage:id,name', 'contractor:id,name'])
            ->get()
            ->flatMap(function (Document $document) {
                $net = ProjectCostCalculator::documentNetAmount($document);
                $gross = (float) ($document->amount ?? 0);
                $hasVat = is_numeric($document->type_data['tva_pct'] ?? null) && (float) $document->type_data['tva_pct'] > 0 && $document->type === 'invoice';

                $row = [
                    'date' => $document->issued_at?->format('Y-m-d'),
                    'type' => $document->type === 'invoice' ? 'Factura subcontractor' : 'Factura resursa',
                    'number' => $document->invoice_number ?: $document->title,
                    'supplier' => $document->contractor?->name,
                    'supplier_cui' => null,
                    'net' => round($net, 2),
                    'vat' => $hasVat ? round($gross - $net, 2) : null,
                    'total' => $hasVat ? round($gross, 2) : null,
                    'currency' => 'RON',
                    'project' => $document->project?->name,
                    'project_code' => $document->project?->cost_center_code,
                    'phase' => $document->stage?->name,
                    'category' => $document->type === 'invoice' ? 'Subcontractori' : 'Alte costuri',
                    'payment' => $document->payment_status ? (MaterialInvoice::$paymentStatusLabels[$document->payment_status] ?? $document->payment_status) : null,
                    'source' => 'Document',
                    'allocation' => '',
                    'id' => 'DOC-' . $document->id,
                ];

                return self::splitRows($document, $row);
            });

        $expenses = Expense::query()
            ->where('tenant_id', $tenantId)
            ->whereBetween('incurred_on', [$from->toDateString(), $to->toDateString()])
            ->with(['project:id,name,cost_center_code', 'phase:id,name'])
            ->get()
            ->flatMap(function (Expense $expense) {
                $net = (float) $expense->amount_net;
                $vat = $expense->amount_vat !== null ? (float) $expense->amount_vat : null;

                return self::splitRows($expense, [
                    'date' => $expense->incurred_on?->format('Y-m-d'),
                    'type' => 'Cheltuiala',
                    'number' => $expense->document_no,
                    'supplier' => $expense->payee,
                    'supplier_cui' => $expense->payee_cui,
                    'net' => round($net, 2),
                    'vat' => $vat !== null ? round($vat, 2) : null,
                    'total' => round($net + (float) $vat, 2),
                    'currency' => 'RON',
                    'project' => $expense->project?->name,
                    'project_code' => $expense->project?->cost_center_code,
                    'phase' => $expense->phase?->name,
                    'category' => self::CATEGORY_NAMES[$expense->category] ?? 'Alte costuri',
                    'payment' => null,
                    'source' => $expense->description,
                    'allocation' => '',
                    'id' => 'CH-' . $expense->id,
                ]);
            });

        return $invoices->concat($documents)->concat($expenses)
            ->sortBy([['date', 'asc'], ['number', 'asc']])
            ->values()
            ->map(function (array $row) {
                // For information: the books stay in lei.
                $rate = ($row['currency'] ?? 'RON') === 'EUR' || ! $row['date'] ? null : EuroCost::rate($row['date']);

                return $row + [
                    'eur_rate' => $rate,
                    'net_eur' => ($row['currency'] ?? 'RON') === 'EUR' ? $row['net'] : ($rate ? round((float) $row['net'] / $rate, 2) : null),
                ];
            });
    }

    /**
     * A cost split between halls: one row per cost centre, with its share of
     * the net, VAT and total (adding up to the document to the ban).
     *
     * @return array<int, array<string, mixed>>
     */
    private static function splitRows(\Illuminate\Database\Eloquent\Model $source, array $row): array
    {
        $allocation = CostAllocator::for($source);
        if ($allocation === null || $allocation->lines->isEmpty()) {
            return [$row];
        }

        $projects = \App\Models\Project::query()->whereIn('id', $allocation->lines->pluck('project_id'))->get(['id', 'name', 'cost_center_code'])->keyBy('id');
        $net = CostAllocator::split($allocation, (float) $row['net'], $row['vat'] !== null ? (float) $row['vat'] : null);
        $totals = $row['total'] !== null ? CostAllocator::split($allocation, (float) $row['total'], null) : null;

        return array_map(function (array $share, int $index) use ($row, $projects, $totals, $allocation) {
            return array_merge($row, [
                'net' => $share['amount'],
                'vat' => $share['vat'],
                'total' => $totals ? $totals[$index]['amount'] : null,
                'project' => $projects[$share['project_id']]?->name,
                'project_code' => $projects[$share['project_id']]?->cost_center_code,
                'phase' => null,
                'allocation' => $allocation->key_name . ' ' . rtrim(rtrim(number_format($share['share'] * 100, 4, ',', ''), '0'), ',') . '%',
            ]);
        }, $net, array_keys($net));
    }

    public static function spreadsheet(int $tenantId, Carbon $from, Carbon $to): Spreadsheet
    {
        $rows = self::rows($tenantId, $from, $to);
        $companies = TenantCompany::query()->where('tenant_id', $tenantId)->orderBy('name')->get(['name', 'cui']);

        $spreadsheet = new Spreadsheet();
        $sheet = $spreadsheet->getActiveSheet();
        $sheet->setTitle('Documente de cost');
        $sheet->setCellValue('A1', 'Documente de cost pe santiere, ' . $from->format('d.m.Y') . ' - ' . $to->format('d.m.Y'));
        $sheet->setCellValue('A2', $companies->map(fn ($company) => $company->name . ' (CUI ' . $company->cui . ')')->join(', ') ?: '');
        $sheet->getStyle('A1')->getFont()->setBold(true)->setSize(12);

        $sheet->fromArray(self::COLUMNS, null, 'A4');
        $sheet->getStyle('A4:S4')->getFont()->setBold(true);
        $sheet->getStyle('A4:S4')->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setRGB('F1F5F9');

        $line = 5;
        foreach ($rows as $row) {
            $sheet->fromArray(array_values($row), null, 'A' . $line, true);
            $line++;
        }

        if ($rows->isNotEmpty()) {
            $sheet->setCellValue('E' . $line, 'Total');
            $sheet->setCellValue('F' . $line, '=SUM(F5:F' . ($line - 1) . ')');
            $sheet->getStyle('E' . $line . ':F' . $line)->getFont()->setBold(true);
        }

        $sheet->getStyle('F5:H' . max(5, $line))->getNumberFormat()->setFormatCode('#,##0.00');
        $sheet->getStyle('R5:R' . max(5, $line))->getNumberFormat()->setFormatCode('0.0000');
        $sheet->getStyle('S5:S' . max(5, $line))->getNumberFormat()->setFormatCode('#,##0.00');
        if ($rows->isNotEmpty()) {
            $sheet->setCellValue('S' . $line, '=SUM(S5:S' . ($line - 1) . ')');
            $sheet->getStyle('S' . $line)->getFont()->setBold(true);
        }
        foreach (['A' => 12, 'B' => 20, 'C' => 18, 'D' => 32, 'E' => 14, 'F' => 16, 'G' => 12, 'H' => 14, 'I' => 8, 'J' => 32, 'K' => 14, 'L' => 26, 'M' => 16, 'N' => 16, 'O' => 16, 'P' => 22, 'Q' => 12, 'R' => 12, 'S' => 16] as $column => $width) {
            $sheet->getColumnDimension($column)->setWidth($width);
        }
        $sheet->freezePane('A5');
        $sheet->setAutoFilter('A4:S' . max(4, $line - 1));

        $summary = $spreadsheet->createSheet();
        $summary->setTitle('Total pe santiere');
        $categories = array_values(self::CATEGORY_NAMES);
        $summary->fromArray(array_merge(['Santier (centru de cost)', 'Cod centru cost'], $categories, ['Total fara TVA', 'Randuri']), null, 'A1');
        $summary->getStyle('A1:I1')->getFont()->setBold(true);

        $line = 2;
        foreach ($rows->groupBy(fn ($row) => $row['project'] ?? 'Fara santier')->sortKeys() as $project => $group) {
            $values = [$project, $group->first()['project_code'] ?? null];
            foreach ($categories as $category) {
                $values[] = round((float) $group->where('category', $category)->sum('net'), 2);
            }
            $values[] = round((float) $group->sum('net'), 2);
            $values[] = $group->count();
            $summary->fromArray($values, null, 'A' . $line++, true);
        }
        $summary->getStyle('C2:H' . max(2, $line))->getNumberFormat()->setFormatCode('#,##0.00');
        foreach (['A' => 36, 'B' => 14, 'C' => 14, 'D' => 14, 'E' => 16, 'F' => 14, 'G' => 14, 'H' => 16, 'I' => 10] as $column => $width) {
            $summary->getColumnDimension($column)->setWidth($width);
        }

        $spreadsheet->setActiveSheetIndex(0);

        return $spreadsheet;
    }
}

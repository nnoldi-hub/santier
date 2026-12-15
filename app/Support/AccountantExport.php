<?php

namespace App\Support;

use App\Models\Document;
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
        'Santier (centru de cost)', 'Etapa', 'Categorie', 'Status plata', 'Sursa', 'ID Modulia',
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
            ->with(['project:id,name', 'phase:id,name'])
            ->get()
            ->map(function (MaterialInvoice $invoice) {
                $net = ProjectCostCalculator::materialInvoiceNetAmount($invoice);
                $credit = $net < 0;

                return [
                    'date' => $invoice->issue_date?->format('Y-m-d'),
                    'type' => $credit ? 'Storno materiale' : 'Factura materiale',
                    'number' => $invoice->invoice_no,
                    'supplier' => $invoice->supplier_name,
                    'supplier_cui' => $invoice->supplier_cui,
                    'net' => round($net, 2),
                    'vat' => $invoice->amount_vat !== null ? round((float) $invoice->amount_vat, 2) : null,
                    'total' => $invoice->amount_total !== null ? round((float) $invoice->amount_total, 2) : null,
                    'currency' => $invoice->currency ?: 'RON',
                    'project' => $invoice->project?->name,
                    'phase' => $invoice->phase?->name,
                    'category' => 'Materiale',
                    'payment' => MaterialInvoice::$paymentStatusLabels[$invoice->payment_status] ?? $invoice->payment_status,
                    'source' => $invoice->source === MaterialInvoice::SOURCE_EFACTURA_XML ? 'e-Factura' : 'Introdusa manual',
                    'id' => 'MI-' . $invoice->id,
                ];
            });

        $documents = Document::query()
            ->where('tenant_id', $tenantId)
            ->whereIn('type', ProjectCostCalculator::COST_DOCUMENT_TYPES)
            ->whereBetween('issued_at', [$from->toDateString(), $to->toDateString()])
            ->with(['project:id,name', 'stage:id,name', 'contractor:id,name'])
            ->get()
            ->map(function (Document $document) {
                $net = ProjectCostCalculator::documentNetAmount($document);
                $gross = (float) ($document->amount ?? 0);
                $hasVat = is_numeric($document->type_data['tva_pct'] ?? null) && (float) $document->type_data['tva_pct'] > 0 && $document->type === 'invoice';

                return [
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
                    'phase' => $document->stage?->name,
                    'category' => $document->type === 'invoice' ? 'Subcontractori' : 'Alte costuri',
                    'payment' => $document->payment_status ? (MaterialInvoice::$paymentStatusLabels[$document->payment_status] ?? $document->payment_status) : null,
                    'source' => 'Document',
                    'id' => 'DOC-' . $document->id,
                ];
            });

        return $invoices->concat($documents)
            ->sortBy([['date', 'asc'], ['number', 'asc']])
            ->values();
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
        $sheet->getStyle('A4:O4')->getFont()->setBold(true);
        $sheet->getStyle('A4:O4')->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setRGB('F1F5F9');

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
        foreach (['A' => 12, 'B' => 20, 'C' => 18, 'D' => 32, 'E' => 14, 'F' => 16, 'G' => 12, 'H' => 14, 'I' => 8, 'J' => 32, 'K' => 26, 'L' => 16, 'M' => 16, 'N' => 16, 'O' => 12] as $column => $width) {
            $sheet->getColumnDimension($column)->setWidth($width);
        }
        $sheet->freezePane('A5');
        $sheet->setAutoFilter('A4:O' . max(4, $line - 1));

        $summary = $spreadsheet->createSheet();
        $summary->setTitle('Total pe santiere');
        $summary->fromArray(['Santier (centru de cost)', 'Materiale', 'Subcontractori', 'Alte costuri', 'Total fara TVA', 'Documente'], null, 'A1');
        $summary->getStyle('A1:F1')->getFont()->setBold(true);

        $line = 2;
        foreach ($rows->groupBy(fn ($row) => $row['project'] ?? 'Fara santier')->sortKeys() as $project => $group) {
            $byCategory = fn (string $category) => round((float) $group->where('category', $category)->sum('net'), 2);
            $summary->fromArray([
                $project,
                $byCategory('Materiale'),
                $byCategory('Subcontractori'),
                $byCategory('Alte costuri'),
                round((float) $group->sum('net'), 2),
                $group->count(),
            ], null, 'A' . $line++, true);
        }
        $summary->getStyle('B2:E' . max(2, $line))->getNumberFormat()->setFormatCode('#,##0.00');
        foreach (['A' => 36, 'B' => 16, 'C' => 16, 'D' => 16, 'E' => 16, 'F' => 12] as $column => $width) {
            $summary->getColumnDimension($column)->setWidth($width);
        }

        $spreadsheet->setActiveSheetIndex(0);

        return $spreadsheet;
    }
}

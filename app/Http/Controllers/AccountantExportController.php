<?php

namespace App\Http\Controllers;

use App\Models\MaterialInvoice;
use App\Support\AccountantExport;
use App\Support\TenantContext;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Export pentru contabil: the cost documents of one month, with the site
 * and phase of each, as Excel.
 */
class AccountantExportController extends Controller
{
    public function download(Request $request): StreamedResponse
    {
        $this->authorize('viewAny', MaterialInvoice::class);

        $data = $request->validate([
            'luna' => ['nullable', 'date_format:Y-m'],
        ]);

        $month = isset($data['luna'])
            ? Carbon::createFromFormat('Y-m-d', $data['luna'] . '-01')
            : now()->subMonthNoOverflow();
        $from = $month->copy()->startOfMonth();
        $to = $month->copy()->endOfMonth();

        $spreadsheet = AccountantExport::spreadsheet(TenantContext::id($request->user()), $from, $to);

        return response()->streamDownload(function () use ($spreadsheet) {
            (new Xlsx($spreadsheet))->save('php://output');
        }, 'costuri-santiere-' . $from->format('Y-m') . '.xlsx', [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        ]);
    }
}

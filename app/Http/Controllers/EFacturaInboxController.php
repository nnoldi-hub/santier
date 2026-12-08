<?php

namespace App\Http\Controllers;

use App\Models\AnafConnection;
use App\Models\EFacturaInboxMessage;
use App\Models\MaterialInvoice;
use App\Models\TenantCompany;
use App\Support\Anaf\AnafOAuth;
use App\Support\Anaf\EFacturaInboxSync;
use App\Support\DemoScope;
use App\Support\TenantContext;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Facturi materiale > Facturi din SPV: the received invoices downloaded from
 * ANAF. Import opens the usual e-Factura preview with the downloaded ZIP.
 */
class EFacturaInboxController extends Controller
{
    private const FILTERS = ['de-importat', 'importate', 'ignorate', 'toate'];

    public function index(Request $request): Response
    {
        $this->authorize('create', MaterialInvoice::class);

        $user = $request->user();
        $tenantId = TenantContext::id($user);
        $filter = in_array($request->query('filtru'), self::FILTERS, true) ? $request->query('filtru') : 'de-importat';

        $query = EFacturaInboxMessage::query()->where('tenant_id', $tenantId);
        match ($filter) {
            'de-importat' => $query->whereIn('status', [EFacturaInboxMessage::STATUS_NEW, EFacturaInboxMessage::STATUS_PENDING, EFacturaInboxMessage::STATUS_ERROR]),
            'importate' => $query->where('status', EFacturaInboxMessage::STATUS_IMPORTED),
            'ignorate' => $query->where('status', EFacturaInboxMessage::STATUS_IGNORED),
            default => null,
        };

        $counts = EFacturaInboxMessage::query()
            ->where('tenant_id', $tenantId)
            ->selectRaw('status, count(*) as total')
            ->groupBy('status')
            ->pluck('total', 'status');

        $connection = AnafConnection::query()->with('connectedBy:id,name')->where('tenant_id', $tenantId)->first();

        return Inertia::render('MaterialInvoices/Inbox', [
            'filter' => $filter,
            'counts' => [
                'de-importat' => (int) (($counts[EFacturaInboxMessage::STATUS_NEW] ?? 0) + ($counts[EFacturaInboxMessage::STATUS_PENDING] ?? 0) + ($counts[EFacturaInboxMessage::STATUS_ERROR] ?? 0)),
                'importate' => (int) ($counts[EFacturaInboxMessage::STATUS_IMPORTED] ?? 0),
                'ignorate' => (int) ($counts[EFacturaInboxMessage::STATUS_IGNORED] ?? 0),
                'toate' => (int) $counts->sum(),
            ],
            'messages' => $query
                ->orderByDesc('anaf_created_at')
                ->orderByDesc('id')
                ->paginate(50)
                ->withQueryString()
                ->through(fn (EFacturaInboxMessage $message) => [
                    'id' => $message->id,
                    'status' => $message->status,
                    'status_label' => EFacturaInboxMessage::$statusLabels[$message->status] ?? $message->status,
                    'cui' => $message->cui,
                    'received_at' => $message->anaf_created_at?->format('Y-m-d H:i'),
                    'supplier_name' => $message->supplier_name,
                    'supplier_cui' => $message->supplier_cui,
                    'invoice_no' => $message->invoice_no,
                    'issue_date' => $message->issue_date?->format('Y-m-d'),
                    'total' => $message->total !== null ? (float) $message->total : null,
                    'currency' => $message->currency,
                    'is_credit_note' => $message->document_type === 'credit_note',
                    'material_invoice_id' => $message->material_invoice_id,
                    'error' => $message->error,
                ]),
            'connection' => $connection ? [
                'connected_by' => $connection->connectedBy?->name,
                'connected_at' => $connection->created_at?->format('Y-m-d H:i'),
                'expires_at' => $connection->expires_at?->format('Y-m-d'),
                'last_synced_at' => $connection->last_synced_at?->format('Y-m-d H:i'),
                'last_error' => $connection->last_error,
            ] : null,
            'configured' => AnafOAuth::isConfigured(),
            'canManage' => ! DemoScope::isDemoUser($user) && (TenantContext::isSuperadmin($user) || $user->hasRole('tenant_admin')),
            'companies' => TenantCompany::query()->where('tenant_id', $tenantId)->orderBy('name')->get(['name', 'cui']),
        ]);
    }

    public function sync(Request $request): RedirectResponse
    {
        $this->authorize('create', MaterialInvoice::class);

        $connection = AnafConnection::query()->where('tenant_id', TenantContext::id($request->user()))->first();
        if (! $connection) {
            return back()->with('error', 'Contul nu este conectat la ANAF.');
        }

        $result = EFacturaInboxSync::run($connection);

        if ($result['errors'] !== []) {
            return back()->with('error', implode(' ', array_unique($result['errors'])));
        }

        return back()->with('success', $result['new'] === 0
            ? 'Nicio factura noua in SPV.'
            : $result['new'] . ' facturi noi descarcate din SPV.');
    }

    /**
     * Opens the e-Factura import preview with the downloaded ZIP.
     */
    public function import(Request $request, EFacturaInboxMessage $message): RedirectResponse
    {
        $this->authorize('create', MaterialInvoice::class);
        abort_unless((int) $message->tenant_id === TenantContext::id($request->user()), 404);

        if ($message->status === EFacturaInboxMessage::STATUS_IMPORTED && $message->material_invoice_id) {
            return redirect()->route('material-invoices.edit', $message->material_invoice_id);
        }

        if (! $message->file_path || ! Storage::disk('local')->exists($message->file_path)) {
            return back()->with('error', 'Factura nu este inca descarcata din SPV. Apasa "Sincronizeaza acum".');
        }

        $token = $message->importToken();
        $request->session()->put('efactura_upload_names.' . $token, 'SPV: ' . trim(($message->supplier_name ?? 'factura') . ' ' . ($message->invoice_no ?? '')));

        return redirect()->route('material-invoices.import.show', $token);
    }

    public function ignore(Request $request, EFacturaInboxMessage $message): RedirectResponse
    {
        return $this->setStatus($request, $message, EFacturaInboxMessage::STATUS_IGNORED, 'Factura a fost mutata la ignorate.');
    }

    /**
     * Back from "ignored", or a new download attempt after an error.
     */
    public function restore(Request $request, EFacturaInboxMessage $message): RedirectResponse
    {
        if ($message->status === EFacturaInboxMessage::STATUS_ERROR) {
            $message->file_path = null;
        }

        return $this->setStatus($request, $message, $message->file_path ? EFacturaInboxMessage::STATUS_NEW : EFacturaInboxMessage::STATUS_PENDING, 'Factura a revenit la "De importat".');
    }

    private function setStatus(Request $request, EFacturaInboxMessage $message, string $status, string $flash): RedirectResponse
    {
        $this->authorize('create', MaterialInvoice::class);
        abort_unless((int) $message->tenant_id === TenantContext::id($request->user()), 404);

        if ($message->status === EFacturaInboxMessage::STATUS_IMPORTED) {
            return back()->with('error', 'Factura este deja importata.');
        }

        $message->forceFill(['status' => $status, 'error' => $status === EFacturaInboxMessage::STATUS_PENDING ? null : $message->error])->save();

        return back()->with('success', $flash);
    }
}

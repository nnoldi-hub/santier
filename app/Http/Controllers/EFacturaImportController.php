<?php

namespace App\Http\Controllers;

use App\Models\EFacturaInboxMessage;
use App\Models\Material;
use App\Models\MaterialInvoice;
use App\Models\Project;
use App\Support\DemoScope;
use App\Support\EFactura\EFacturaImporter;
use App\Support\EFactura\EFacturaParseException;
use App\Support\EFactura\SupplierProductMatcher;
use App\Support\EFactura\UblInvoiceParser;
use App\Support\TenantContext;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Facturi materiale > Import e-Factura: upload the XML (or the ZIP from
 * SPV), check the preview and the material of each line, then import.
 */
class EFacturaImportController extends Controller
{
    private const DISK = 'local';

    public function create(Request $request): Response
    {
        $this->authorize('create', MaterialInvoice::class);

        return Inertia::render('MaterialInvoices/Import', [
            'preview' => null,
        ]);
    }

    /**
     * Stores the uploaded file and redirects to its preview page. The
     * preview is a GET page, so a failed confirmation can send the user
     * back to it with the errors shown (POST -> redirect -> GET).
     */
    public function upload(Request $request): RedirectResponse
    {
        $this->authorize('create', MaterialInvoice::class);

        $request->validate([
            'file' => ['required', 'file', 'max:5120', 'mimes:xml,zip,txt'],
        ], [
            'file.mimes' => 'Incarca fisierul XML al facturii sau arhiva ZIP descarcata din SPV.',
        ]);

        $tenantId = TenantContext::id($request->user());
        $file = $request->file('file');
        $extension = strtolower($file->getClientOriginalExtension()) === 'zip' ? 'zip' : 'xml';
        $token = (string) Str::uuid() . '.' . $extension;
        $storedPath = $file->storeAs($this->directory($tenantId), $token, self::DISK);

        try {
            UblInvoiceParser::parseFile(Storage::disk(self::DISK)->path($storedPath), $token);
        } catch (EFacturaParseException $exception) {
            Storage::disk(self::DISK)->delete($storedPath);

            return redirect()->route('material-invoices.import.create')->with('error', $exception->getMessage());
        }

        // Kept so the preview can show the name the user uploaded.
        $request->session()->put('efactura_upload_names.' . $token, $file->getClientOriginalName());

        return redirect()->route('material-invoices.import.show', $token);
    }

    public function show(Request $request, string $token): Response|RedirectResponse
    {
        $this->authorize('create', MaterialInvoice::class);

        $tenantId = TenantContext::id($request->user());
        $storedPath = $this->directory($tenantId) . '/' . $token;

        if (! Storage::disk(self::DISK)->exists($storedPath)) {
            return redirect()->route('material-invoices.import.create')->with('error', 'Fisierul incarcat nu mai exista. Incarca-l din nou.');
        }

        try {
            $parsed = UblInvoiceParser::parseFile(Storage::disk(self::DISK)->path($storedPath), $token);
        } catch (EFacturaParseException $exception) {
            return redirect()->route('material-invoices.import.create')->with('error', $exception->getMessage());
        }

        return Inertia::render('MaterialInvoices/Import', [
            'preview' => [
                'token' => $token,
                'file_name' => $request->session()->get('efactura_upload_names.' . $token, $token),
                'invoice' => $parsed,
                'problems' => EFacturaImporter::blockingProblems($tenantId, $parsed),
                'warnings' => EFacturaImporter::warnings($tenantId, $parsed),
                'duplicate_invoice_id' => EFacturaImporter::findDuplicate($tenantId, $parsed)?->id,
                'suggestions' => SupplierProductMatcher::suggestForLines($tenantId, $parsed['supplier']['cui'], $parsed['lines']),
            ],
            'projects' => $this->projectOptions($request),
            'costCategories' => MaterialInvoice::$costCategoryLabels,
            'allocationKeys' => \App\Models\AllocationKey::query()->where('tenant_id', $tenantId)->with('group:id,name')->orderBy('name')->get()
                ->map(fn ($key) => ['id' => $key->id, 'name' => $key->name, 'group' => $key->group?->name])->values(),
            'materials' => Material::query()
                ->where('tenant_id', $tenantId)
                ->where('active', true)
                ->orderBy('name')
                ->get(['id', 'name', 'unit']),
            'paymentStatusOptions' => collect(MaterialInvoice::$paymentStatusLabels)
                ->except('cancelled')
                ->map(fn ($label, $value) => ['value' => $value, 'label' => $label])
                ->values(),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $this->authorize('create', MaterialInvoice::class);

        $tenantId = TenantContext::id($request->user());

        $data = $request->validate([
            'token' => ['required', 'string', 'regex:/^[0-9a-f\-]{36}\.(xml|zip)$/'],
            // A shared cost (design, permit) is split between halls with a key instead.
            'allocation_key_id' => ['nullable', 'integer', Rule::exists('allocation_keys', 'id')->where('tenant_id', $tenantId)],
            'cost_category' => ['nullable', Rule::in(array_keys(MaterialInvoice::$costCategoryLabels))],
            'project_id' => ['required_without:allocation_key_id', 'nullable', 'integer', Rule::exists('projects', 'id')->where('tenant_id', $tenantId)],
            'phase_id' => ['nullable', 'integer', Rule::exists('project_phases', 'id')->where('project_id', $request->integer('project_id'))],
            'payment_status' => ['required', Rule::in(array_keys(MaterialInvoice::$paymentStatusLabels))],
            'line_materials' => ['nullable', 'array'],
            'line_materials.*' => ['nullable', 'integer', Rule::exists('materials', 'id')->where('tenant_id', $tenantId)],
        ]);

        $key = ! empty($data['allocation_key_id']) ? \App\Models\AllocationKey::query()->findOrFail($data['allocation_key_id']) : null;
        if ($key) {
            // The invoice is filed on the key's first hall; its cost is split right after.
            $data['project_id'] = array_key_first($key->shares());
            $data['phase_id'] = null;
            if (! $data['project_id']) {
                return back()->with('error', 'Cheia aleasa nu are centre de cost.');
            }
        }

        $project = Project::query()->findOrFail($data['project_id']);
        $this->authorize('update', $project);

        $storedPath = $this->directory($tenantId) . '/' . $data['token'];
        if (! Storage::disk(self::DISK)->exists($storedPath)) {
            return redirect()->route('material-invoices.import.create')->with('error', 'Fisierul incarcat a expirat. Incarca-l din nou.');
        }

        try {
            $parsed = UblInvoiceParser::parseFile(Storage::disk(self::DISK)->path($storedPath), $data['token']);
            $invoice = EFacturaImporter::import($tenantId, $parsed, [
                'project_id' => (int) $data['project_id'],
                'phase_id' => $data['phase_id'] ?? null,
                'payment_status' => $data['payment_status'],
                'cost_category' => $data['cost_category'] ?? 'materials',
                'line_materials' => $data['line_materials'] ?? [],
            ], $storedPath);
        } catch (EFacturaParseException $exception) {
            return redirect()->route('material-invoices.import.show', $data['token'])->with('error', $exception->getMessage());
        }

        $request->session()->forget('efactura_upload_names.' . $data['token']);

        if ($key) {
            \App\Support\CostAllocator::apply($invoice, $key, $request->user()->id);
        }

        // Downloaded from SPV: mark the message in Facturi din SPV.
        EFacturaInboxMessage::query()
            ->where('tenant_id', $tenantId)
            ->where('file_path', $storedPath)
            ->update([
                'status' => EFacturaInboxMessage::STATUS_IMPORTED,
                'material_invoice_id' => $invoice->id,
            ]);

        return redirect()
            ->route('material-invoices.edit', $invoice)
            ->with('success', 'Factura ' . $invoice->invoice_no . ' a fost importata cu ' . $invoice->lines()->count() . ' linii.');
    }

    public function original(Request $request, MaterialInvoice $materialInvoice): StreamedResponse
    {
        $this->authorize('view', $materialInvoice);

        abort_unless($materialInvoice->original_file_path && Storage::disk(self::DISK)->exists($materialInvoice->original_file_path), 404);

        $extension = pathinfo($materialInvoice->original_file_path, PATHINFO_EXTENSION);

        return Storage::disk(self::DISK)->download(
            $materialInvoice->original_file_path,
            'efactura-' . Str::slug((string) $materialInvoice->invoice_no) . '.' . $extension
        );
    }

    private function directory(int $tenantId): string
    {
        return 'efactura/' . $tenantId;
    }

    private function projectOptions(Request $request): array
    {
        $query = Project::query()->with(['phases' => fn ($phases) => $phases->orderBy('order')->select(['id', 'project_id', 'name'])]);
        DemoScope::applyProjectScope($query, $request->user());

        return $query->orderBy('name')
            ->get(['id', 'name'])
            ->map(fn (Project $project) => [
                'id' => $project->id,
                'name' => $project->name,
                'phases' => $project->phases->map(fn ($phase) => ['id' => $phase->id, 'name' => $phase->name])->values(),
            ])
            ->all();
    }
}

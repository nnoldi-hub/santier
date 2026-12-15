<?php

namespace App\Http\Controllers;

use App\Models\AnafConnection;
use App\Models\CostEntry;
use App\Models\EFacturaInboxMessage;
use App\Models\MaterialInvoice;
use App\Models\Project;
use App\Models\TenantCompany;
use App\Support\Anaf\AnafOAuth;
use App\Support\DemoScope;
use App\Support\PricingPlan;
use App\Support\EFactura\EFacturaParseException;
use App\Support\EFactura\EFacturaQuickAllocator;
use App\Support\TenantContext;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Start rapid: from the supplier invoices to the cost of each site, in one
 * page and without setting anything else up first.
 *
 * 1. the company's CUI; 2. invoices from SPV (or uploaded XML/ZIP files);
 * 3. the sites; 4. one site per invoice; 5. cost per site.
 */
class CostStartController extends Controller
{
    private const LIST_LIMIT = 200;

    private const MAX_UPLOAD_FILES = 50;

    public function index(Request $request): Response
    {
        $this->authorize('create', MaterialInvoice::class);

        $user = $request->user();
        $tenantId = TenantContext::id($user);
        $companies = TenantCompany::query()->where('tenant_id', $tenantId)->orderBy('name')->get(['id', 'name', 'cui']);
        $companyCuis = $companies->pluck('cui')->all();
        $connection = AnafConnection::query()->where('tenant_id', $tenantId)->first();

        $projects = Project::query()
            ->where('tenant_id', $tenantId)
            ->where(fn ($query) => $query->whereNull('status')->orWhereNotIn('status', ['completed', 'cancelled']))
            ->orderBy('name')
            ->get(['id', 'name']);

        $costs = CostEntry::query()
            ->where('tenant_id', $tenantId)
            ->whereIn('project_id', $projects->pluck('id'))
            ->selectRaw('project_id, SUM(amount_net) as total, COUNT(*) as entries')
            ->groupBy('project_id')
            ->get()
            ->keyBy('project_id');

        $toAllocate = EFacturaInboxMessage::query()
            ->where('tenant_id', $tenantId)
            ->where('status', EFacturaInboxMessage::STATUS_NEW)
            ->orderByDesc('issue_date')
            ->orderByDesc('id')
            ->limit(self::LIST_LIMIT)
            ->get();

        return Inertia::render('Start/Index', [
            'companies' => $companies,
            'anaf' => [
                'configured' => AnafOAuth::isConfigured(),
                'connected' => (bool) $connection,
                'last_synced_at' => $connection?->last_synced_at?->format('Y-m-d H:i'),
                'last_error' => $connection?->last_error,
            ],
            'canManage' => ! DemoScope::isDemoUser($user) && (TenantContext::isSuperadmin($user) || $user->hasRole('tenant_admin')),
            'projects' => $projects->map(fn (Project $project) => [
                'id' => $project->id,
                'name' => $project->name,
                'cost' => round((float) ($costs[$project->id]->total ?? 0), 2),
                'entries' => (int) ($costs[$project->id]->entries ?? 0),
            ])->values(),
            'invoices' => $toAllocate->map(fn (EFacturaInboxMessage $message) => [
                'id' => $message->id,
                'supplier_name' => $message->supplier_name,
                'supplier_cui' => $message->supplier_cui,
                'invoice_no' => $message->invoice_no,
                'issue_date' => $message->issue_date?->format('Y-m-d'),
                'total' => $message->total !== null ? (float) $message->total : null,
                'currency' => $message->currency,
                'is_credit_note' => $message->document_type === 'credit_note',
                'from_spv' => ! str_starts_with($message->anaf_id, 'upload-'),
                // Addressed to a company that is not one of the account's.
                'other_customer' => $companyCuis !== [] && $message->cui && $message->cui !== '-' && ! in_array($message->cui, $companyCuis, true),
                'customer_cui' => $message->cui,
            ])->values(),
            'counts' => [
                'to_allocate' => EFacturaInboxMessage::query()->where('tenant_id', $tenantId)->where('status', EFacturaInboxMessage::STATUS_NEW)->count(),
                'pending' => EFacturaInboxMessage::query()->where('tenant_id', $tenantId)->where('status', EFacturaInboxMessage::STATUS_PENDING)->count(),
                'errors' => EFacturaInboxMessage::query()->where('tenant_id', $tenantId)->where('status', EFacturaInboxMessage::STATUS_ERROR)->count(),
                'imported' => MaterialInvoice::query()->where('tenant_id', $tenantId)->where('source', MaterialInvoice::SOURCE_EFACTURA_XML)->count(),
            ],
            'maxUploadFiles' => self::MAX_UPLOAD_FILES,
        ]);
    }

    /**
     * Several XML or SPV ZIP files at once, for firms not connected to SPV
     * (or invoices downloaded from the invoicing program).
     */
    public function upload(Request $request): RedirectResponse
    {
        $this->authorize('create', MaterialInvoice::class);
        $tenantId = TenantContext::id($request->user());

        $request->validate([
            'files' => ['required', 'array', 'min:1', 'max:' . self::MAX_UPLOAD_FILES],
            'files.*' => ['file', 'max:10240', function (string $attribute, $file, $fail) {
                if (! in_array(strtolower($file->getClientOriginalExtension()), ['xml', 'zip'], true)) {
                    $fail('Fisierul ' . $file->getClientOriginalName() . ' nu este XML sau ZIP.');
                }
            }],
        ], [
            'files.required' => 'Alege cel putin un fisier XML sau ZIP.',
            'files.max' => 'Cel mult ' . self::MAX_UPLOAD_FILES . ' fisiere odata.',
        ]);

        $result = ['new' => 0, 'duplicate' => 0, 'error' => []];
        foreach ($request->file('files') as $file) {
            $message = EFacturaQuickAllocator::upload($tenantId, $file);
            match ($message->status) {
                EFacturaInboxMessage::STATUS_NEW => $result['new']++,
                EFacturaInboxMessage::STATUS_IMPORTED => $result['duplicate']++,
                default => $result['error'][] = $file->getClientOriginalName() . ': ' . $message->error,
            };
        }

        $text = $result['new'] . ' facturi de alocat';
        if ($result['duplicate']) {
            $text .= ', ' . $result['duplicate'] . ' deja importate';
        }

        return back()->with($result['error'] === [] ? 'success' : 'error', $text . '.' . ($result['error'] === [] ? '' : ' Nu s-au putut citi: ' . implode('; ', $result['error'])));
    }

    /**
     * Quick creation of the sites, one name per line.
     */
    public function projects(Request $request): RedirectResponse
    {
        $this->authorize('create', Project::class);
        $tenantId = TenantContext::id($request->user());

        $data = $request->validate([
            'names' => ['required', 'string', 'max:5000'],
        ], ['names.required' => 'Scrie cel putin un nume de santier.']);

        $names = collect(preg_split('/\r\n|\r|\n/', $data['names']))
            ->map(fn ($name) => trim($name))
            ->filter(fn ($name) => $name !== '' && mb_strlen($name) <= 255)
            ->unique()
            ->take(50);

        $existing = Project::query()->where('tenant_id', $tenantId)->pluck('name')->map(fn ($name) => mb_strtolower($name))->all();
        $created = 0;
        $limitReached = false;
        foreach ($names as $name) {
            if (in_array(mb_strtolower($name), $existing, true)) {
                continue;
            }

            if (! PricingPlan::canCreateProject($request->user())) {
                $limitReached = true;
                break;
            }

            Project::query()->create([
                'tenant_id' => $tenantId,
                'created_by' => $request->user()->id,
                'name' => $name,
                'status' => 'active',
                'start_date' => now()->toDateString(),
            ]);
            $created++;
        }

        if ($limitReached) {
            return back()->with('error', ($created ? $created . ' santiere adaugate. ' : '') . PricingPlan::projectLimitMessage($request->user()));
        }

        return back()->with('success', $created === 0 ? 'Santierele exista deja.' : $created . ' ' . ($created === 1 ? 'santier adaugat.' : 'santiere adaugate.'));
    }

    /**
     * One site per invoice, for many invoices at once.
     */
    public function allocate(Request $request): RedirectResponse
    {
        $this->authorize('create', MaterialInvoice::class);
        $tenantId = TenantContext::id($request->user());

        $data = $request->validate([
            'rows' => ['required', 'array', 'min:1', 'max:' . self::LIST_LIMIT],
            'rows.*.message_id' => ['required', 'integer'],
            'rows.*.project_id' => ['required', 'integer', Rule::exists('projects', 'id')->where('tenant_id', $tenantId)],
        ], ['rows.required' => 'Alege santierul la cel putin o factura.']);

        $done = 0;
        $errors = [];
        foreach ($data['rows'] as $row) {
            $message = EFacturaInboxMessage::query()->where('tenant_id', $tenantId)->find($row['message_id']);
            $project = Project::query()->find($row['project_id']);
            if (! $message || ! $project || $request->user()->cannot('update', $project)) {
                continue;
            }

            try {
                EFacturaQuickAllocator::allocate($tenantId, $message, (int) $project->id);
                $done++;
            } catch (EFacturaParseException $exception) {
                $errors[] = ($message->invoice_no ?: '#' . $message->id) . ': ' . $exception->getMessage();
            }
        }

        $text = $done . ' ' . ($done === 1 ? 'factura pusa' : 'facturi puse') . ' pe santiere.';

        return back()->with($errors === [] ? 'success' : 'error', $errors === [] ? $text : $text . ' Nu s-au putut importa: ' . implode(' ', $errors));
    }
}

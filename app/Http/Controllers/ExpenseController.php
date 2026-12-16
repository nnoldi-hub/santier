<?php

namespace App\Http\Controllers;

use App\Models\AllocationKey;
use App\Models\CostAllocation;
use App\Models\Expense;
use App\Models\Project;
use App\Support\CostAllocator;
use App\Support\TenantContext;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Cheltuieli: costs without a supplier invoice (permit tax, fees, notary),
 * on one project or split between the halls of a site.
 */
class ExpenseController extends Controller
{
    public function index(Request $request): Response
    {
        $this->authorize('create', Project::class);
        $tenantId = TenantContext::id($request->user());

        $month = $request->query('luna') && preg_match('/^\d{4}-\d{2}$/', (string) $request->query('luna'))
            ? Carbon::createFromFormat('Y-m-d', $request->query('luna') . '-01')
            : now()->startOfMonth();

        $expenses = Expense::query()
            ->where('tenant_id', $tenantId)
            ->whereBetween('incurred_on', [$month->copy()->startOfMonth()->toDateString(), $month->copy()->endOfMonth()->toDateString()])
            ->with('project:id,name')
            ->orderByDesc('incurred_on')
            ->orderByDesc('id')
            ->get();

        $allocations = CostAllocation::query()
            ->where('tenant_id', $tenantId)
            ->where('source_type', (new Expense())->getMorphClass())
            ->whereIn('source_id', $expenses->pluck('id'))
            ->withCount('lines')
            ->get()
            ->keyBy('source_id');

        return Inertia::render('Expenses/Index', [
            'month' => $month->format('Y-m'),
            'expenses' => $expenses->map(fn (Expense $expense) => [
                'id' => $expense->id,
                'date' => $expense->incurred_on?->format('Y-m-d'),
                'description' => $expense->description,
                'payee' => $expense->payee,
                'payee_cui' => $expense->payee_cui,
                'document_no' => $expense->document_no,
                'category_label' => Expense::$categoryLabels[$expense->category] ?? $expense->category,
                'amount_net' => (float) $expense->amount_net,
                'amount_vat' => $expense->amount_vat !== null ? (float) $expense->amount_vat : null,
                'project' => $expense->project?->name,
                'allocation' => isset($allocations[$expense->id]) ? $allocations[$expense->id]->key_name . ' · ' . $allocations[$expense->id]->lines_count . ' centre de cost' : null,
                'has_file' => (bool) $expense->file_path,
            ])->values(),
            'total' => round((float) $expenses->sum('amount_net'), 2),
            'projects' => Project::query()->where('tenant_id', $tenantId)
                ->where(fn ($query) => $query->whereNull('status')->orWhereNotIn('status', ['completed', 'cancelled']))
                ->orderBy('name')->get(['id', 'name']),
            'keys' => AllocationKey::query()->where('tenant_id', $tenantId)->with('group:id,name')->orderBy('name')->get()
                ->map(fn (AllocationKey $key) => ['id' => $key->id, 'name' => $key->name, 'group' => $key->group?->name])->values(),
            'categories' => Expense::$categoryLabels,
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $this->authorize('create', Project::class);
        $tenantId = TenantContext::id($request->user());

        $data = $request->validate([
            'description' => ['required', 'string', 'max:255'],
            'payee' => ['nullable', 'string', 'max:255'],
            'payee_cui' => ['nullable', 'string', 'max:20', 'regex:/^\s*(RO)?\s*\d{2,10}\s*$/i'],
            'document_no' => ['nullable', 'string', 'max:100'],
            'incurred_on' => ['required', 'date'],
            'category' => ['required', Rule::in(array_keys(Expense::$categoryLabels))],
            'amount_net' => ['required', 'numeric', 'not_in:0', 'min:-999999999', 'max:999999999'],
            'amount_vat' => ['nullable', 'numeric', 'min:-999999999', 'max:999999999'],
            'project_id' => ['nullable', 'required_without:allocation_key_id', 'integer', Rule::exists('projects', 'id')->where('tenant_id', $tenantId)],
            'allocation_key_id' => ['nullable', 'required_without:project_id', 'integer', Rule::exists('allocation_keys', 'id')->where('tenant_id', $tenantId)],
            'file' => ['nullable', 'file', 'max:10240', 'mimes:pdf,jpg,jpeg,png,xml,zip'],
        ], [
            'project_id.required_without' => 'Alege santierul sau o cheie de impartire.',
            'allocation_key_id.required_without' => 'Alege santierul sau o cheie de impartire.',
            'payee_cui.regex' => 'CUI-ul are doar cifre, eventual cu RO in fata (ex. RO35695784).',
        ]);

        $key = ! empty($data['allocation_key_id']) ? AllocationKey::query()->findOrFail($data['allocation_key_id']) : null;
        $projectId = $key ? null : (int) $data['project_id'];
        if ($projectId) {
            $this->authorize('update', Project::query()->findOrFail($projectId));
        }

        $expense = DB::transaction(function () use ($request, $data, $tenantId, $projectId, $key) {
            $path = $request->file('file')?->store('cheltuieli/' . $tenantId, 'local');

            // Saved without firing the ledger first, so a split expense is
            // never written as a cost of one project.
            $expense = Expense::withoutEvents(fn () => Expense::create([
                'tenant_id' => $tenantId,
                'project_id' => $projectId,
                'phase_id' => $projectId && ($data['category'] ?? 'other') === 'other'
                    ? (\App\Models\ProjectPhase::documentationPhaseIds([(int) $projectId])[(int) $projectId] ?? null)
                    : null,
                'category' => $data['category'],
                'description' => $data['description'],
                'payee' => $data['payee'] ?? null,
                // Digits only, like the supplier CUIs from e-Factura.
                'payee_cui' => ! empty($data['payee_cui']) ? preg_replace('/\D/', '', $data['payee_cui']) : null,
                'document_no' => $data['document_no'] ?? null,
                'incurred_on' => $data['incurred_on'],
                'amount_net' => $data['amount_net'],
                'amount_vat' => $data['amount_vat'] ?? null,
                'file_path' => $path,
                'file_name' => $request->file('file')?->getClientOriginalName(),
                'created_by' => $request->user()->id,
            ]));

            if ($key) {
                CostAllocator::apply($expense, $key, $request->user()->id);
            } else {
                \App\Support\CostLedger::sync($expense);
            }

            return $expense;
        });

        return redirect()->route('expenses.index', ['luna' => Carbon::parse($expense->incurred_on)->format('Y-m')])
            ->with('success', 'Cheltuiala a fost inregistrata' . ($key ? ' si impartita dupa cheia „' . $key->name . '”.' : '.'));
    }

    public function destroy(Request $request, Expense $expense): RedirectResponse
    {
        $this->authorize('create', Project::class);

        if ($expense->file_path) {
            Storage::disk('local')->delete($expense->file_path);
        }
        $expense->delete();

        return back()->with('success', 'Cheltuiala a fost stearsa.');
    }

    public function file(Request $request, Expense $expense): StreamedResponse
    {
        $this->authorize('create', Project::class);
        abort_unless($expense->file_path && Storage::disk('local')->exists($expense->file_path), 404);

        return Storage::disk('local')->download($expense->file_path, $expense->file_name ?: basename($expense->file_path));
    }
}

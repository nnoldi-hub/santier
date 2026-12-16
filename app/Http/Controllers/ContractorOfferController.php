<?php

namespace App\Http\Controllers;

use App\Models\ContractorOffer;
use App\Models\ContractorOfferAmendment;
use App\Models\CostEntry;
use App\Models\Document;
use App\Models\Expense;
use App\Models\MaterialInvoice;
use App\Models\Project;
use App\Models\ProjectGroup;
use App\Models\Scopes\TenantScope;
use App\Support\ContractorOffers;
use App\Support\EuroCost;
use App\Support\TenantContext;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;
use RuntimeException;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Offers from builders, compared side by side; the accepted one is the
 * contract and the budget of its phase.
 */
class ContractorOfferController extends Controller
{
    public function group(Request $request, ProjectGroup $group): Response
    {
        $this->assertTenant($request, (int) $group->tenant_id);

        return $this->page($request, $group->projects()->get(), null, $group, $request->user()->can('create', Project::class));
    }

    public function project(Request $request, Project $project): Response
    {
        $this->authorize('view', $project);

        return $this->page($request, collect([$project]), $project, null, $request->user()->can('update', $project));
    }

    public function store(Request $request): RedirectResponse
    {
        [$project, $group] = $this->owner($request);
        $data = $this->validated($request, $group, true);

        $offer = ContractorOffer::create($data + [
            'tenant_id' => (int) ($project?->tenant_id ?? $group->tenant_id),
            'project_id' => $project?->id,
            'project_group_id' => $project ? null : $group->id,
            'status' => ContractorOffer::STATUS_RECEIVED,
            'created_by' => $request->user()->id,
        ]);
        $this->storeFile($request, $offer);

        return back()->with('success', 'Oferta ' . $offer->contractor_name . ' a fost adaugata.');
    }

    public function update(Request $request, ContractorOffer $offer): RedirectResponse
    {
        [, $group] = $this->ownerOf($request, $offer);
        $data = $this->validated($request, $group, false);

        try {
            $offer->update($data);
            $this->storeFile($request, $offer);
            ContractorOffers::refreshBudget($offer->fresh(), $request->user()->id);
        } catch (RuntimeException $exception) {
            return back()->with('error', $exception->getMessage());
        }

        if ($offer->isAccepted()) {
            ContractorOffers::linkExisting($offer->fresh());
        }

        return back()->with('success', 'Oferta a fost salvata.');
    }

    public function destroy(Request $request, ContractorOffer $offer): RedirectResponse
    {
        $this->ownerOf($request, $offer);

        if ($offer->isAccepted()) {
            ContractorOffers::withdraw($offer, $request->user()->id);
        }
        if ($offer->file_path) {
            Storage::disk('local')->delete($offer->file_path);
        }
        $offer->delete();

        return back()->with('success', 'Oferta a fost stearsa.');
    }

    public function accept(Request $request, ContractorOffer $offer): RedirectResponse
    {
        $this->ownerOf($request, $offer);

        try {
            ContractorOffers::accept($offer, $request->user()->id);
        } catch (RuntimeException $exception) {
            return back()->with('error', $exception->getMessage());
        }

        $linked = ContractorOffers::linkedSources($offer)->count();

        return back()->with('success', 'Contract: ' . $offer->contractor_name . ' – ' . $offer->work . '. Valoarea a intrat in bugetul etapei „' . $offer->phaseName() . '”'
            . ($linked ? '; ' . $linked . ($linked === 1 ? ' factura legata' : ' facturi legate') . ' dupa CUI.' : '.'));
    }

    public function withdraw(Request $request, ContractorOffer $offer): RedirectResponse
    {
        $this->ownerOf($request, $offer);
        ContractorOffers::withdraw($offer, $request->user()->id);

        return back()->with('success', 'Oferta nu mai este contract; bugetul etapei a fost scos.');
    }

    public function reject(Request $request, ContractorOffer $offer): RedirectResponse
    {
        $this->ownerOf($request, $offer);

        if ($offer->isAccepted()) {
            ContractorOffers::withdraw($offer, $request->user()->id, ContractorOffer::STATUS_REJECTED);
        } else {
            $offer->update(['status' => $offer->status === ContractorOffer::STATUS_REJECTED ? ContractorOffer::STATUS_RECEIVED : ContractorOffer::STATUS_REJECTED]);
        }

        return back()->with('success', 'Am salvat starea ofertei.');
    }

    public function storeAmendment(Request $request, ContractorOffer $offer): RedirectResponse
    {
        $this->ownerOf($request, $offer);
        $data = $request->validate([
            'description' => ['required', 'string', 'max:255'],
            'amount' => ['required', 'numeric', 'between:-999999999,999999999', 'not_in:0'],
            'signed_on' => ['nullable', 'date'],
        ], ['description.required' => 'Scrie ce schimba actul aditional.', 'amount.not_in' => 'Suma nu poate fi 0.']);

        $offer->amendments()->create($data + ['tenant_id' => $offer->tenant_id]);
        ContractorOffers::refreshBudget($offer->fresh(), $request->user()->id);

        return back()->with('success', 'Actul aditional a fost adaugat; bugetul s-a actualizat.');
    }

    public function destroyAmendment(Request $request, ContractorOfferAmendment $amendment): RedirectResponse
    {
        $offer = ContractorOffer::query()->findOrFail($amendment->contractor_offer_id);
        $this->ownerOf($request, $offer);
        $amendment->delete();
        ContractorOffers::refreshBudget($offer->fresh(), $request->user()->id);

        return back()->with('success', 'Actul aditional a fost sters; bugetul s-a actualizat.');
    }

    /**
     * Links (or unlinks) one invoice to the contract by hand: when the CUI is
     * missing, or the builder has two contracts on the same halls.
     */
    public function link(Request $request, ContractorOffer $offer): RedirectResponse
    {
        $this->ownerOf($request, $offer);
        $data = $request->validate(['source' => ['required', 'string', 'max:255'], 'unlink' => ['nullable', 'boolean']]);

        $source = $this->source($data['source'], $offer);
        if (! empty($data['unlink'])) {
            abort_unless((int) $source->contractor_offer_id === (int) $offer->id, 422);
            ContractorOffers::unlink($source);

            return back()->with('success', 'Factura nu mai este legata de contract.');
        }

        ContractorOffers::link($source, $offer);

        return back()->with('success', 'Factura a fost legata de contract.');
    }

    public function file(Request $request, ContractorOffer $offer): StreamedResponse
    {
        $this->assertTenant($request, (int) $offer->tenant_id);
        abort_unless($offer->file_path && Storage::disk('local')->exists($offer->file_path), 404);

        return Storage::disk('local')->download($offer->file_path, $offer->file_name ?: basename($offer->file_path));
    }

    public function benchmarkGroup(Request $request, ProjectGroup $group): RedirectResponse
    {
        $this->assertTenant($request, (int) $group->tenant_id);
        $this->authorize('create', Project::class);
        $group->update(['benchmark_eur_sqm' => $this->benchmark($request)]);

        return back()->with('success', 'Reperul pe m² a fost salvat.');
    }

    public function benchmarkProject(Request $request, Project $project): RedirectResponse
    {
        $this->authorize('update', $project);
        $project->update(['benchmark_eur_sqm' => $this->benchmark($request)]);

        return back()->with('success', 'Reperul pe m² a fost salvat.');
    }

    private function page(Request $request, Collection $projects, ?Project $project, ?ProjectGroup $group, bool $canEdit): Response
    {
        $projectIds = $projects->pluck('id')->map(fn ($id) => (int) $id)->all();
        $area = $projects->every(fn (Project $each) => $each->area_sqm !== null && (float) $each->area_sqm > 0) && $projects->isNotEmpty()
            ? (float) $projects->sum(fn (Project $each) => (float) $each->area_sqm) : null;
        $latest = EuroCost::latestRate();

        $offers = ContractorOffer::query()
            ->when($project, fn ($query) => $query->where('project_id', $project->id))
            ->when(! $project, fn ($query) => $query->whereNull('project_id')->where('project_group_id', $group->id))
            ->with('amendments')
            ->orderBy('work')->orderBy('id')
            ->get();

        $rows = $offers->map(function (ContractorOffer $offer) use ($area, $latest) {
            $ron = $offer->amountRon();
            $value = $offer->contractValueRon();
            $eur = $offer->currency === 'EUR' ? (float) $offer->amount : ($latest ? round($ron / (EuroCost::rate($offer->offer_date ?? now()) ?? $latest['rate']), 2) : null);
            $invoiced = $offer->isAccepted() ? ContractorOffers::invoiced($offer) : 0.0;

            return [
                'id' => $offer->id,
                'work' => $offer->work,
                'contractor_name' => $offer->contractor_name,
                'contractor_cui' => $offer->contractor_cui,
                'currency' => $offer->currency,
                'amount' => (float) $offer->amount,
                'exchange_rate' => $offer->exchange_rate !== null ? (float) $offer->exchange_rate : null,
                'amount_ron' => $ron,
                'amount_eur' => $eur,
                'per_sqm_eur' => $area && $eur ? round($eur / $area, 2) : null,
                'offer_date' => $offer->offer_date?->format('Y-m-d'),
                'valid_until' => $offer->valid_until?->format('Y-m-d'),
                'status' => $offer->status,
                'phase_name' => $offer->phaseName(),
                'category' => $offer->category,
                'allocation_key_id' => $offer->allocation_key_id,
                'contract_no' => $offer->contract_no,
                'accepted_on' => $offer->accepted_on?->format('Y-m-d'),
                'notes' => $offer->notes,
                'file_url' => $offer->file_path ? route('contractor-offers.file', $offer) : null,
                'file_name' => $offer->file_name,
                'amendments' => $offer->amendments->map(fn (ContractorOfferAmendment $amendment) => [
                    'id' => $amendment->id,
                    'description' => $amendment->description,
                    'amount' => (float) $amendment->amount,
                    'amount_ron' => $offer->toRon((float) $amendment->amount),
                    'signed_on' => $amendment->signed_on?->format('Y-m-d'),
                ])->values(),
                'contract_value' => $value,
                'invoiced' => $invoiced,
                'remaining' => round($value - $invoiced, 2),
                'invoiced_pct' => $value > 0 ? (int) round(100 * $invoiced / $value) : null,
                'over' => $offer->isAccepted() && $invoiced > $value + 0.01,
                'linked' => $offer->isAccepted() ? $this->sourceRows(ContractorOffers::linkedSources($offer)) : [],
                'unlinked' => $offer->isAccepted() ? $this->sourceRows(ContractorOffers::unlinkedMatches($offer)) : [],
            ];
        });

        $euro = EuroCost::total(array_values(EuroCost::forProjects($projects)));
        $benchmark = $project ? $project->benchmark_eur_sqm : $group->benchmark_eur_sqm;

        return Inertia::render('ContractorOffers/Index', [
            'scope' => $project
                ? ['type' => 'project', 'id' => $project->id, 'name' => $project->name]
                : ['type' => 'group', 'id' => $group->id, 'name' => $group->name, 'halls' => count($projectIds)],
            'works' => $rows->groupBy(fn (array $row) => ContractorOffers::normalize($row['work']))
                ->map(fn (Collection $items) => ['work' => $items->first()['work'], 'offers' => $items->sortBy('amount_ron')->values()])
                ->values(),
            'area' => $area,
            'benchmark' => [
                'eur_sqm' => $benchmark !== null ? (float) $benchmark : null,
                'real_eur_sqm' => $euro['per_sqm_eur'] ?? null,
                'pct' => $benchmark && ($euro['per_sqm_eur'] ?? null) ? (int) round(100 * $euro['per_sqm_eur'] / (float) $benchmark) : null,
                'total_eur' => $benchmark && $area ? round((float) $benchmark * $area, 2) : null,
                'contracted_ron' => round($rows->where('status', ContractorOffer::STATUS_ACCEPTED)->sum('contract_value'), 2),
            ],
            'latestRate' => $latest,
            'keys' => $group ? $group->allocationKeys()->get(['id', 'name']) : [],
            'categories' => [
                'subcontractors' => 'Subcontractori (lucrari)',
                'materials' => 'Materiale',
                'equipment' => 'Utilaje',
                'labor' => 'Manopera',
                'other' => 'Servicii, taxe, proiectare',
            ],
            'statuses' => ContractorOffer::$statusLabels,
            'backUrl' => $project ? route('cost-tracking.show', $project) : route('project-groups.show', $group),
            'canEdit' => $canEdit,
        ]);
    }

    /**
     * @param  Collection<int, Model>  $sources
     */
    private function sourceRows(Collection $sources): array
    {
        return $sources->map(function (Model $source) {
            $amount = (float) CostEntry::withoutGlobalScope(TenantScope::class)
                ->where('source_type', $source->getMorphClass())->where('source_id', $source->getKey())->sum('amount_net');

            [$label, $date] = match (true) {
                $source instanceof MaterialInvoice => ['Factura ' . ($source->invoice_no ?? '') . ' · ' . ($source->supplier_name ?? ''), $source->issue_date],
                $source instanceof Expense => [trim(($source->document_no ? $source->document_no . ' · ' : '') . $source->description), $source->incurred_on],
                $source instanceof Document => ['Document ' . ($source->invoice_number ?? $source->title ?? ''), $source->issued_at],
            };

            return [
                'value' => $source->getMorphClass() . ':' . $source->getKey(),
                'label' => trim($label, ' ·'),
                'date' => $date ? \Illuminate\Support\Carbon::parse($date)->format('Y-m-d') : null,
                'amount' => round($amount, 2),
            ];
        })->sortBy('date')->values()->all();
    }

    private function source(string $value, ContractorOffer $offer): Model
    {
        $position = strrpos($value, ':');
        abort_if($position === false, 422);
        $type = substr($value, 0, $position);
        $id = (int) substr($value, $position + 1);

        $class = \Illuminate\Database\Eloquent\Relations\Relation::getMorphedModel($type) ?? $type;
        abort_unless(in_array($class, ContractorOffers::SOURCES, true), 422);

        $source = $class::query()->findOrFail($id);
        $onProjects = CostEntry::query()->where('source_type', $type)->where('source_id', $id)
            ->whereIn('project_id', ContractorOffers::projectIds($offer))->exists();
        abort_unless($onProjects, 422, 'Factura nu este pe acest santier.');

        return $source;
    }

    private function validated(Request $request, ?ProjectGroup $group, bool $creating): array
    {
        $required = $creating ? 'required' : 'sometimes';
        $data = $request->validate([
            'work' => [$required, 'string', 'max:255'],
            'contractor_name' => [$required, 'string', 'max:255'],
            'contractor_cui' => ['nullable', 'string', 'max:20', 'regex:/^\s*(RO)?\s*\d{2,10}\s*$/i'],
            'currency' => [$required, Rule::in(['RON', 'EUR'])],
            'amount' => [$required, 'numeric', 'min:0.01', 'max:9999999999'],
            'offer_date' => ['nullable', 'date'],
            'valid_until' => ['nullable', 'date'],
            'phase_name' => ['nullable', 'string', 'max:255'],
            'category' => ['nullable', Rule::in(['subcontractors', 'materials', 'equipment', 'labor', 'other'])],
            'allocation_key_id' => ['nullable', 'integer', $group ? Rule::exists('allocation_keys', 'id')->where('project_group_id', $group->id) : 'prohibited'],
            'contract_no' => ['nullable', 'string', 'max:255'],
            'notes' => ['nullable', 'string', 'max:2000'],
            'file' => ['nullable', 'file', 'max:20480', 'mimes:pdf,jpg,jpeg,png,xlsx,xls,docx,doc'],
        ], [
            'work.required' => 'Scrie lucrarea, ex. Structura metalica.',
            'contractor_name.required' => 'Scrie numele constructorului.',
            'amount.required' => 'Scrie valoarea ofertei (fara TVA).',
            'contractor_cui.regex' => 'CUI-ul are doar cifre, eventual cu RO in fata.',
        ]);
        unset($data['file']);

        if (array_key_exists('contractor_cui', $data)) {
            $data['contractor_cui'] = $data['contractor_cui'] ? preg_replace('/\D/', '', $data['contractor_cui']) : null;
        }
        if (array_key_exists('category', $data) && ! $data['category']) {
            $data['category'] = 'subcontractors';
        }

        // EUR: the BNR rate of the offer date, kept with the offer.
        if (($data['currency'] ?? null) === 'EUR') {
            try {
                $data['exchange_rate'] = ContractorOffers::rateFor($data['offer_date'] ?? null);
            } catch (RuntimeException $exception) {
                throw \Illuminate\Validation\ValidationException::withMessages(['currency' => $exception->getMessage()]);
            }
        } elseif (($data['currency'] ?? null) === 'RON') {
            $data['exchange_rate'] = null;
        }

        return $data;
    }

    private function storeFile(Request $request, ContractorOffer $offer): void
    {
        if (! $request->hasFile('file')) {
            return;
        }

        if ($offer->file_path) {
            Storage::disk('local')->delete($offer->file_path);
        }
        $file = $request->file('file');
        $path = $file->store('contractor-offers/' . $offer->tenant_id, 'local');
        $offer->update(['file_path' => $path, 'file_name' => $file->getClientOriginalName()]);
    }

    private function benchmark(Request $request): ?float
    {
        $data = $request->validate(['benchmark_eur_sqm' => ['nullable', 'numeric', 'min:0', 'max:1000000']]);

        return isset($data['benchmark_eur_sqm']) && $data['benchmark_eur_sqm'] !== '' ? round((float) $data['benchmark_eur_sqm'], 2) : null;
    }

    /**
     * @return array{0: ?Project, 1: ?ProjectGroup}
     */
    private function owner(Request $request): array
    {
        $data = $request->validate([
            'project_id' => ['nullable', 'integer', 'required_without:project_group_id'],
            'project_group_id' => ['nullable', 'integer'],
        ]);

        if (! empty($data['project_id'])) {
            $project = Project::query()->findOrFail($data['project_id']);
            $this->authorize('update', $project);

            return [$project, null];
        }

        $group = ProjectGroup::query()->findOrFail($data['project_group_id']);
        $this->assertTenant($request, (int) $group->tenant_id);
        $this->authorize('create', Project::class);

        return [null, $group];
    }

    /**
     * @return array{0: ?Project, 1: ?ProjectGroup}
     */
    private function ownerOf(Request $request, ContractorOffer $offer): array
    {
        $this->assertTenant($request, (int) $offer->tenant_id);

        if ($offer->project_id) {
            $project = Project::query()->findOrFail($offer->project_id);
            $this->authorize('update', $project);

            return [$project, null];
        }

        $this->authorize('create', Project::class);

        return [null, ProjectGroup::query()->findOrFail($offer->project_group_id)];
    }

    private function assertTenant(Request $request, int $tenantId): void
    {
        abort_unless($tenantId === TenantContext::id($request->user()), 404);
    }
}

<?php

namespace App\Http\Controllers;

use App\Models\AllocationKey;
use App\Models\AllocationKeyLine;
use App\Models\Project;
use App\Models\ProjectGroup;
use App\Models\Quote;
use App\Support\PricingPlan;
use App\Support\ProjectCostCalculator;
use App\Support\TenantContext;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Santiere cu mai multe centre de cost: a site (group) with its projects
 * (e.g. 11 halls), the overview of all of them, and the allocation keys
 * for shared costs.
 */
class ProjectGroupController extends Controller
{
    public function index(Request $request): Response
    {
        $tenantId = TenantContext::id($request->user());

        return Inertia::render('ProjectGroups/Index', [
            'groups' => ProjectGroup::query()
                ->where('tenant_id', $tenantId)
                ->withCount('projects')
                ->orderBy('name')
                ->get(['id', 'name']),
            'canManage' => $request->user()->can('create', Project::class),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $this->authorize('create', Project::class);
        $tenantId = TenantContext::id($request->user());

        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'hall_names' => ['nullable', 'string', 'max:5000'],
        ]);

        $group = ProjectGroup::create(['tenant_id' => $tenantId, 'name' => $data['name']]);
        $created = $this->createProjects($request, $group, (string) ($data['hall_names'] ?? ''));

        return redirect()->route('project-groups.show', $group)
            ->with($created['limit'] ? 'error' : 'success', $created['limit'] ?: 'Santierul a fost creat' . ($created['count'] ? ' cu ' . $created['count'] . ' centre de cost.' : '.'));
    }

    public function show(Request $request, ProjectGroup $group): Response
    {
        $tenantId = TenantContext::id($request->user());
        abort_unless((int) $group->tenant_id === $tenantId, 404);

        // Natural order: Hala C2 before Hala C10, as in the accounting program.
        $projects = $group->projects()->get()->sortBy('name', SORT_NATURAL | SORT_FLAG_CASE)->values();
        $euro = \App\Support\EuroCost::forProjects($projects);
        $rows = $projects->map(function (Project $project) use ($euro, $group) {
            $health = ProjectCostCalculator::projectHealth($project);
            $sold = (float) Quote::query()->where('tenant_id', $project->tenant_id)->where('project_id', $project->id)->where('status', 'accepted')->sum('total_net');

            return [
                'id' => $project->id,
                'name' => $project->name,
                'cost_center_code' => $project->cost_center_code,
                'area_sqm' => $project->area_sqm !== null ? (float) $project->area_sqm : null,
                'actual_eur' => $euro[$project->id]['eur'],
                'per_sqm' => $euro[$project->id]['per_sqm'],
                'per_sqm_eur' => $euro[$project->id]['per_sqm_eur'],
                'budget' => $health['budget'],
                'actual' => $health['actual']['total'],
                'progress_pct' => $health['progress'],
                'forecast' => $health['health']['forecast'],
                'forecast_vs_budget' => $health['health']['forecast_vs_budget'],
                'sold' => $sold > 0 ? round($sold, 2) : null,
                ...$this->benchmarkStatus($health['health'], $euro[$project->id]['per_sqm_eur'], $project->benchmark_eur_sqm ?? $group->benchmark_eur_sqm),
            ];
        })->values();

        $sum = fn (string $field) => round((float) $rows->sum(fn ($row) => (float) ($row[$field] ?? 0)), 2);

        return Inertia::render('ProjectGroups/Show', [
            'group' => ['id' => $group->id, 'name' => $group->name, 'notes' => $group->notes],
            'projects' => $rows,
            'totals' => [
                'budget' => $rows->contains(fn ($row) => $row['budget'] !== null) ? $sum('budget') : null,
                'actual' => $sum('actual'),
                // A hall without a forecast counts with what it has spent.
                'forecast' => round((float) $rows->sum(fn ($row) => (float) ($row['forecast'] ?? $row['actual'])), 2),
                'sold' => $rows->contains(fn ($row) => $row['sold'] !== null) ? $sum('sold') : null,
            ],
            'euro' => \App\Support\EuroCost::total(array_values($euro)),
            'latestRate' => \App\Support\EuroCost::latestRate(),
            'keys' => $group->allocationKeys()->with('lines')->get()->map(fn (AllocationKey $key) => [
                'id' => $key->id,
                'name' => $key->name,
                'method' => $key->method,
                'method_label' => AllocationKey::$methodLabels[$key->method] ?? $key->method,
                'weights' => $key->lines->mapWithKeys(fn (AllocationKeyLine $line) => [$line->project_id => (float) $line->weight]),
                'shares' => collect($key->shares())->map(fn ($share) => round($share * 100, 4)),
            ])->values(),
            'methods' => AllocationKey::$methodLabels,
            'freeProjects' => Project::query()
                ->where('tenant_id', $tenantId)
                ->whereNull('project_group_id')
                ->where(fn ($query) => $query->whereNull('status')->orWhereNotIn('status', ['completed', 'cancelled']))
                ->orderBy('name')
                ->get(['id', 'name']),
            'canManage' => $request->user()->can('create', Project::class),
            'permits' => \App\Support\PermitChecklist::summary($group->permitItems()->get()),
        ]);
    }

    public function update(Request $request, ProjectGroup $group): RedirectResponse
    {
        $this->authorizeGroup($request, $group);

        $group->update($request->validate([
            'name' => ['required', 'string', 'max:255'],
            'notes' => ['nullable', 'string', 'max:2000'],
        ]));

        return back()->with('success', 'Santierul a fost actualizat.');
    }

    public function destroy(Request $request, ProjectGroup $group): RedirectResponse
    {
        $this->authorizeGroup($request, $group);

        // Projects stay, without the site; keys go. Costs already split keep their shares.
        $group->delete();

        return redirect()->route('project-groups.index')->with('success', 'Santierul a fost sters. Proiectele lui au ramas.');
    }

    /**
     * Adds existing projects to the site, or creates new ones by name.
     */
    public function attach(Request $request, ProjectGroup $group): RedirectResponse
    {
        $this->authorizeGroup($request, $group);
        $tenantId = (int) $group->tenant_id;

        $data = $request->validate([
            'project_ids' => ['nullable', 'array'],
            'project_ids.*' => ['integer', Rule::exists('projects', 'id')->where('tenant_id', $tenantId)],
            'hall_names' => ['nullable', 'string', 'max:5000'],
        ]);

        $attached = Project::query()->where('tenant_id', $tenantId)->whereIn('id', $data['project_ids'] ?? [])->update(['project_group_id' => $group->id]);
        $created = $this->createProjects($request, $group, (string) ($data['hall_names'] ?? ''));

        if ($created['limit']) {
            return back()->with('error', $created['limit']);
        }

        return back()->with('success', ($attached + $created['count']) . ' centre de cost adaugate pe santier.');
    }

    public function detach(Request $request, ProjectGroup $group, Project $project): RedirectResponse
    {
        $this->authorizeGroup($request, $group);
        abort_unless((int) $project->project_group_id === (int) $group->id, 404);

        DB::transaction(function () use ($group, $project) {
            $project->update(['project_group_id' => null]);
            AllocationKeyLine::query()
                ->whereIn('allocation_key_id', $group->allocationKeys()->pluck('id'))
                ->where('project_id', $project->id)
                ->delete();
        });

        return back()->with('success', $project->name . ' a fost scos de pe santier. Costurile deja impartite raman.');
    }

    /**
     * The accounting cost centre code of each project of the site.
     */
    public function updateCodes(Request $request, ProjectGroup $group): RedirectResponse
    {
        $this->authorizeGroup($request, $group);

        $data = $request->validate([
            'codes' => ['required', 'array'],
            'codes.*' => ['nullable', 'string', 'max:50'],
            'areas' => ['nullable', 'array'],
            'areas.*' => ['nullable', 'numeric', 'min:0', 'max:99999999'],
        ], ['areas.*.numeric' => 'Suprafata se scrie ca numar, ex. 590.']);

        $projects = $group->projects()->get()->keyBy('id');
        $codes = collect($data['codes'])
            ->mapWithKeys(fn ($code, $projectId) => [(int) $projectId => trim((string) $code) ?: null])
            ->filter(fn ($code, $projectId) => $projects->has($projectId));

        $duplicates = $codes->filter()->map(fn ($code) => mb_strtolower($code))->duplicates();
        if ($duplicates->isNotEmpty()) {
            return back()->withErrors(['codes' => 'Acelasi cod apare la mai multe centre de cost: ' . $duplicates->unique()->implode(', ') . '.']);
        }

        $usedElsewhere = Project::query()
            ->where('tenant_id', $group->tenant_id)
            ->whereNotIn('id', $projects->keys())
            ->whereNotNull('cost_center_code')
            ->get(['name', 'cost_center_code'])
            ->filter(fn (Project $project) => $codes->filter()->map(fn ($code) => mb_strtolower($code))->contains(mb_strtolower($project->cost_center_code)));
        if ($usedElsewhere->isNotEmpty()) {
            return back()->withErrors(['codes' => 'Codul ' . $usedElsewhere->first()->cost_center_code . ' este folosit deja la proiectul ' . $usedElsewhere->first()->name . '.']);
        }

        foreach ($codes as $projectId => $code) {
            $projects[$projectId]->update(['cost_center_code' => $code]);
        }

        foreach ($data['areas'] ?? [] as $projectId => $area) {
            if ($projects->has((int) $projectId)) {
                $projects[(int) $projectId]->update(['area_sqm' => $area === null || $area === '' ? null : round((float) $area, 2)]);
            }
        }

        return back()->with('success', 'Codurile si suprafetele centrelor de cost au fost salvate.');
    }

    public function storeKey(Request $request, ProjectGroup $group): RedirectResponse
    {
        $this->authorizeGroup($request, $group);
        $data = $this->validateKey($request, $group);

        DB::transaction(function () use ($group, $data) {
            $key = AllocationKey::create([
                'tenant_id' => $group->tenant_id,
                'project_group_id' => $group->id,
                'name' => $data['name'],
                'method' => $data['method'],
            ]);
            $this->saveWeights($key, $data['weights']);
        });

        return back()->with('success', 'Cheia „' . $data['name'] . '” a fost salvata.');
    }

    public function updateKey(Request $request, ProjectGroup $group, AllocationKey $key): RedirectResponse
    {
        $this->authorizeGroup($request, $group);
        abort_unless((int) $key->project_group_id === (int) $group->id, 404);
        $data = $this->validateKey($request, $group);

        DB::transaction(function () use ($key, $data) {
            $key->update(['name' => $data['name'], 'method' => $data['method']]);
            $key->lines()->delete();
            $this->saveWeights($key, $data['weights']);
        });

        return back()->with('success', 'Cheia a fost actualizata. Costurile impartite deja raman cu procentele de atunci.');
    }

    public function destroyKey(Request $request, ProjectGroup $group, AllocationKey $key): RedirectResponse
    {
        $this->authorizeGroup($request, $group);
        abort_unless((int) $key->project_group_id === (int) $group->id, 404);

        $key->delete();

        return back()->with('success', 'Cheia a fost stearsa. Costurile impartite cu ea raman.');
    }

    /**
     * @return array{count: int, limit: ?string}
     */
    private function createProjects(Request $request, ProjectGroup $group, string $names): array
    {
        $names = collect(preg_split('/\r\n|\r|\n/', $names))
            ->map(fn ($name) => trim($name))
            ->filter(fn ($name) => $name !== '' && mb_strlen($name) <= 255)
            ->unique()
            ->take(100);

        $count = 0;
        foreach ($names as $name) {
            if (! PricingPlan::canCreateProject($request->user())) {
                return ['count' => $count, 'limit' => PricingPlan::projectLimitMessage($request->user())];
            }

            Project::create([
                'tenant_id' => $group->tenant_id,
                'project_group_id' => $group->id,
                'created_by' => $request->user()->id,
                'name' => $name,
                'status' => 'active',
                'start_date' => now()->toDateString(),
            ]);
            $count++;
        }

        return ['count' => $count, 'limit' => null];
    }

    private function validateKey(Request $request, ProjectGroup $group): array
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'method' => ['required', Rule::in(array_keys(AllocationKey::$methodLabels))],
            'weights' => ['required', 'array'],
            'weights.*' => ['nullable', 'numeric', 'min:0', 'max:9999999999'],
        ], ['weights.required' => 'Completeaza ponderile pe santiere.']);

        $groupProjects = $group->projects()->pluck('id')->map(fn ($id) => (int) $id)->all();
        $weights = collect($data['weights'])
            ->mapWithKeys(fn ($weight, $projectId) => [(int) $projectId => (float) $weight])
            ->filter(fn ($weight, $projectId) => in_array($projectId, $groupProjects, true) && $weight > 0);

        if ($weights->count() < 2) {
            abort(back()->withErrors(['weights' => 'Cheia trebuie sa aiba cel putin doua centre de cost cu pondere mai mare ca zero.'])->withInput());
        }

        if ($data['method'] === AllocationKey::METHOD_PERCENT && abs($weights->sum() - 100) > 0.01) {
            abort(back()->withErrors(['weights' => 'Procentele trebuie sa insumeze 100% (acum: ' . rtrim(rtrim(number_format($weights->sum(), 2, ',', ''), '0'), ',') . '%).'])->withInput());
        }

        $data['weights'] = $weights->all();

        return $data;
    }

    private function saveWeights(AllocationKey $key, array $weights): void
    {
        foreach ($weights as $projectId => $weight) {
            AllocationKeyLine::create(['allocation_key_id' => $key->id, 'project_id' => $projectId, 'weight' => $weight]);
        }
    }

    private function authorizeGroup(Request $request, ProjectGroup $group): void
    {
        abort_unless((int) $group->tenant_id === TenantContext::id($request->user()), 404);
        $this->authorize('create', Project::class);
    }

    /**
     * No budget but a benchmark per m2: how much of it is spent.
     */
    private function benchmarkStatus(array $health, ?float $perSqmEur, mixed $benchmark): array
    {
        if ($health['status'] === \App\Support\ProjectCostCalculator::HEALTH_NO_BUDGET && $benchmark && $perSqmEur !== null) {
            $pct = (int) round(100 * $perSqmEur / (float) $benchmark);

            return ['status' => $pct > 100 ? 'benchmark_over' : 'benchmark', 'status_label' => $pct . '% din reper'];
        }

        return ['status' => $health['status'], 'status_label' => $health['status_label']];
    }
}

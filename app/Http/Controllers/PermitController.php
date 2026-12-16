<?php

namespace App\Http\Controllers;

use App\Models\AllocationKey;
use App\Models\CostEntry;
use App\Models\PermitItem;
use App\Models\Project;
use App\Models\ProjectGroup;
use App\Support\CostAllocator;
use App\Support\PermitChecklist;
use App\Support\TenantContext;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/**
 * "Documentatie si autorizare": the papers needed before work starts, for a
 * project or for a whole site with several halls.
 */
class PermitController extends Controller
{
    public function project(Request $request, Project $project): Response|RedirectResponse
    {
        $this->authorize('view', $project);

        // A hall of a site with its own checklist: the site's list.
        $own = PermitItem::query()->where('project_id', $project->id)->exists();
        if (! $own && $project->project_group_id && PermitItem::query()->where('project_group_id', $project->project_group_id)->whereNull('project_id')->exists()) {
            return redirect()->route('permits.group', $project->project_group_id);
        }

        return $this->page($request, collect([$project]), $project, null, $request->user()->can('update', $project));
    }

    public function group(Request $request, ProjectGroup $group): Response
    {
        $this->assertGroup($request, $group);

        $projects = $group->projects()->get()->sortBy('name', SORT_NATURAL | SORT_FLAG_CASE)->values();

        return $this->page($request, $projects, null, $group, $request->user()->can('create', Project::class));
    }

    public function startProject(Request $request, Project $project): RedirectResponse
    {
        $this->authorize('update', $project);

        return $this->started(PermitChecklist::start(collect([$project]), $project, null), route('permits.project', $project));
    }

    public function startGroup(Request $request, ProjectGroup $group): RedirectResponse
    {
        $this->assertGroup($request, $group);
        $this->authorize('create', Project::class);

        $projects = $group->projects()->get();
        if ($projects->isEmpty()) {
            return back()->with('error', 'Santierul nu are inca centre de cost (hale).');
        }

        return $this->started(PermitChecklist::start($projects, null, $group), route('permits.group', $group));
    }

    public function store(Request $request): RedirectResponse
    {
        [$project, $group] = $this->owner($request);
        $data = $this->validated($request, $project, $group);

        PermitItem::create($data + [
            'tenant_id' => (int) ($project?->tenant_id ?? $group->tenant_id),
            'project_id' => $project?->id,
            'project_group_id' => $project ? null : $group->id,
            'status' => $data['status'] ?? PermitItem::STATUS_TODO,
            'sort_order' => (int) PermitItem::query()
                ->when($project, fn ($query) => $query->where('project_id', $project->id))
                ->when(! $project, fn ($query) => $query->whereNull('project_id')->where('project_group_id', $group->id))
                ->max('sort_order') + 10,
        ]);

        PermitChecklist::syncProgress($project, $group);

        return back()->with('success', 'Actul a fost adaugat in lista.');
    }

    public function update(Request $request, PermitItem $item): RedirectResponse
    {
        [$project, $group] = $this->ownerOf($request, $item);
        $data = $this->validated($request, $project, $group);

        // Obtained without a date: today.
        if (($data['status'] ?? null) === PermitItem::STATUS_OBTAINED && empty($data['obtained_on']) && ! $item->obtained_on) {
            $data['obtained_on'] = now()->toDateString();
        }
        if (($data['status'] ?? null) === PermitItem::STATUS_SUBMITTED && empty($data['submitted_on']) && ! $item->submitted_on) {
            $data['submitted_on'] = now()->toDateString();
        }

        $item->update($data);
        PermitChecklist::syncProgress($project, $group);

        return back()->with('success', 'Am salvat „' . $item->name . '”.');
    }

    public function destroy(Request $request, PermitItem $item): RedirectResponse
    {
        [$project, $group] = $this->ownerOf($request, $item);
        $item->delete();
        PermitChecklist::syncProgress($project, $group);

        return back()->with('success', 'Actul a fost scos din lista.');
    }

    /**
     * Estimated total into the cost budget of the documentation phase. For a
     * site, split between the halls with a key.
     */
    public function budget(Request $request): RedirectResponse
    {
        [$project, $group] = $this->owner($request);

        $items = PermitItem::query()
            ->when($project, fn ($query) => $query->where('project_id', $project->id))
            ->when(! $project, fn ($query) => $query->whereNull('project_id')->where('project_group_id', $group->id))
            ->get();
        $total = (float) (PermitChecklist::summary($items)['estimated'] ?? 0);
        if ($total <= 0) {
            return back()->with('error', 'Completeaza intai costul estimat la actele din lista.');
        }

        if ($project) {
            $amounts = [$project->id => $total];
        } else {
            $data = $request->validate([
                'allocation_key_id' => ['required', 'integer', Rule::exists('allocation_keys', 'id')->where('project_group_id', $group->id)],
            ], ['allocation_key_id.required' => 'Alege cheia dupa care se imparte bugetul pe hale.']);
            $key = AllocationKey::query()->findOrFail($data['allocation_key_id']);
            $shares = $key->shares();
            if (count($shares) < 1) {
                return back()->with('error', 'Cheia nu are hale cu pondere.');
            }
            $amounts = CostAllocator::amounts($total, $shares);
        }

        $count = PermitChecklist::putInBudget($amounts, $request->user()->id);

        return back()->with('success', 'Bugetul etapei Documentatie si autorizare a fost pus pe ' . $count . ($count === 1 ? ' centru de cost' : ' centre de cost') . ' (o versiune noua de buget; restul bugetului ramane la fel).');
    }

    private function page(Request $request, Collection $projects, ?Project $project, ?ProjectGroup $group, bool $canEdit): Response
    {
        $tenantId = (int) ($project?->tenant_id ?? $group->tenant_id);
        $projectIds = $projects->pluck('id')->map(fn ($id) => (int) $id)->all();

        $items = PermitItem::query()
            ->when($project, fn ($query) => $query->where('project_id', $project->id))
            ->when(! $project, fn ($query) => $query->whereNull('project_id')->where('project_group_id', $group->id))
            ->orderBy('sort_order')->orderBy('id')
            ->get();

        $phaseIds = \App\Models\ProjectPhase::documentationPhaseIds($projectIds);
        $phaseActual = 0.0;
        foreach ($projects as $each) {
            if (isset($phaseIds[$each->id])) {
                $phaseActual += \App\Support\ProjectCostCalculator::actualCosts($each, $phaseIds[$each->id])['total'];
            }
        }

        return Inertia::render('Permits/Show', [
            'scope' => $project
                ? ['type' => 'project', 'id' => $project->id, 'name' => $project->name]
                : ['type' => 'group', 'id' => $group->id, 'name' => $group->name, 'halls' => count($projectIds)],
            'items' => $items->map(fn (PermitItem $item) => [
                'id' => $item->id,
                'name' => $item->name,
                'authority' => $item->authority,
                'status' => $item->status,
                'required_before_start' => $item->required_before_start,
                'submitted_on' => $item->submitted_on?->format('Y-m-d'),
                'obtained_on' => $item->obtained_on?->format('Y-m-d'),
                'expires_on' => $item->expires_on?->format('Y-m-d'),
                'estimated_cost' => $item->estimated_cost !== null ? (float) $item->estimated_cost : null,
                'document_no' => $item->document_no,
                'notes' => $item->notes,
                'cost_source' => $item->cost_source_type ? $item->cost_source_type . ':' . $item->cost_source_id : '',
                'actual_cost' => PermitChecklist::linkedCost($item, $projectIds),
            ])->values(),
            'summary' => PermitChecklist::summary($items),
            'phase' => [
                'ready' => count($phaseIds) === count($projectIds),
                'with_phase' => count($phaseIds),
                'actual' => round($phaseActual, 2),
            ],
            'costOptions' => PermitChecklist::costOptions($tenantId, $projectIds),
            'statuses' => PermitItem::$statusLabels,
            'keys' => $group ? $group->allocationKeys()->get(['id', 'name']) : [],
            'projectGroup' => $project && $project->project_group_id ? ProjectGroup::query()->find($project->project_group_id, ['id', 'name']) : null,
            'backUrl' => $project ? route('cost-tracking.show', $project) : route('project-groups.show', $group),
            'canEdit' => $canEdit,
        ]);
    }

    private function started(array $result, string $url): RedirectResponse
    {
        $parts = [];
        if ($result['phases'] > 0) {
            $parts[] = 'etapa adaugata pe ' . $result['phases'] . ($result['phases'] === 1 ? ' centru de cost' : ' centre de cost');
        }
        if ($result['items'] > 0) {
            $parts[] = 'lista cu ' . $result['items'] . ' acte pregatita';
        }
        if ($result['moved'] > 0) {
            $parts[] = $result['moved'] . ($result['moved'] === 1 ? ' cost comun mutat' : ' costuri comune mutate') . ' pe etapa';
        }

        return redirect($url)->with('success', $parts === [] ? 'Etapa Documentatie si autorizare era deja pregatita.' : 'Documentatie si autorizare: ' . implode(', ', $parts) . '.');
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
        $this->assertGroup($request, $group);
        $this->authorize('create', Project::class);

        return [null, $group];
    }

    /**
     * @return array{0: ?Project, 1: ?ProjectGroup}
     */
    private function ownerOf(Request $request, PermitItem $item): array
    {
        abort_unless((int) $item->tenant_id === TenantContext::id($request->user()), 404);

        if ($item->project_id) {
            $project = Project::query()->findOrFail($item->project_id);
            $this->authorize('update', $project);

            return [$project, null];
        }

        $group = ProjectGroup::query()->findOrFail($item->project_group_id);
        $this->authorize('create', Project::class);

        return [null, $group];
    }

    private function validated(Request $request, ?Project $project, ?ProjectGroup $group): array
    {
        $data = $request->validate([
            'name' => ['sometimes', 'required', 'string', 'max:255'],
            'authority' => ['nullable', 'string', 'max:255'],
            'status' => ['sometimes', Rule::in(array_keys(PermitItem::$statusLabels))],
            'required_before_start' => ['sometimes', 'boolean'],
            'submitted_on' => ['nullable', 'date'],
            'obtained_on' => ['nullable', 'date'],
            'expires_on' => ['nullable', 'date'],
            'estimated_cost' => ['nullable', 'numeric', 'min:0', 'max:999999999'],
            'document_no' => ['nullable', 'string', 'max:255'],
            'notes' => ['nullable', 'string', 'max:2000'],
            'cost_source' => ['nullable', 'string', 'max:255'],
        ], ['name.required' => 'Scrie numele actului.']);

        if (array_key_exists('cost_source', $data)) {
            $data += $this->costSource($data['cost_source'], $project, $group);
            unset($data['cost_source']);
        }

        return $data;
    }

    /**
     * "type:id" of a cost recorded on these projects, or nothing.
     */
    private function costSource(?string $value, ?Project $project, ?ProjectGroup $group): array
    {
        if (! $value) {
            return ['cost_source_type' => null, 'cost_source_id' => null];
        }

        $position = strrpos($value, ':');
        $type = $position === false ? '' : substr($value, 0, $position);
        $id = $position === false ? 0 : (int) substr($value, $position + 1);
        $projectIds = $project ? [$project->id] : $group->projects()->pluck('id')->all();

        $exists = CostEntry::query()->where('source_type', $type)->where('source_id', $id)->whereIn('project_id', $projectIds)->exists();
        abort_unless($exists, 422, 'Costul ales nu este pe acest santier.');

        return ['cost_source_type' => $type, 'cost_source_id' => $id];
    }

    private function assertGroup(Request $request, ProjectGroup $group): void
    {
        abort_unless((int) $group->tenant_id === TenantContext::id($request->user()), 404);
    }
}

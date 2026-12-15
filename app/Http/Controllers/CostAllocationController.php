<?php

namespace App\Http\Controllers;

use App\Models\AllocationKey;
use App\Models\Project;
use App\Support\CostAllocator;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use InvalidArgumentException;

/**
 * Splits an existing cost (invoice, cost document, expense) between the
 * halls of a site with a key, or puts it back on one project.
 */
class CostAllocationController extends Controller
{
    public function store(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'type' => ['required', Rule::in(array_keys(CostAllocator::SOURCE_TYPES))],
            'id' => ['required', 'integer'],
            'allocation_key_id' => ['required', 'integer'],
        ]);

        $source = CostAllocator::resolveSource($data['type'], (int) $data['id']);
        $this->authorizeSource($request, $source);
        $key = AllocationKey::query()->findOrFail($data['allocation_key_id']);

        foreach (array_keys($key->shares()) as $projectId) {
            $this->authorize('update', Project::query()->findOrFail($projectId));
        }

        try {
            $allocation = CostAllocator::apply($source, $key, $request->user()->id);
        } catch (InvalidArgumentException $exception) {
            return back()->with('error', $exception->getMessage());
        }

        return back()->with('success', 'Costul a fost impartit pe ' . $allocation->lines->count() . ' centre de cost dupa cheia „' . $key->name . '”.');
    }

    public function destroy(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'type' => ['required', Rule::in(array_keys(CostAllocator::SOURCE_TYPES))],
            'id' => ['required', 'integer'],
        ]);

        $source = CostAllocator::resolveSource($data['type'], (int) $data['id']);
        $this->authorizeSource($request, $source);

        if ($data['type'] === 'expense' && ! $source->getAttribute('project_id')) {
            return back()->with('error', 'Cheltuiala nu are un santier propriu. Alege intai santierul ei, apoi anuleaza impartirea.');
        }

        CostAllocator::clear($source);

        return back()->with('success', 'Impartirea a fost anulata: costul este din nou doar pe ' . (Project::query()->find($source->getAttribute('project_id'))?->name ?? 'santierul lui') . '.');
    }

    private function authorizeSource(Request $request, Model $source): void
    {
        $projectId = $source->getAttribute('project_id');

        if ($projectId) {
            $this->authorize('update', Project::query()->findOrFail($projectId));

            return;
        }

        $this->authorize('create', Project::class);
    }
}

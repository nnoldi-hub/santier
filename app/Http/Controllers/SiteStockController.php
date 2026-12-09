<?php

namespace App\Http\Controllers;

use App\Models\Project;
use App\Models\ProjectPhase;
use App\Models\SiteStockMovement;
use App\Support\SiteStock;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Stoc santier: what entered the site from invoices, what was consumed per
 * phase, returns, transfers between sites and what is left on site.
 */
class SiteStockController extends Controller
{
    private const HISTORY_LIMIT = 300;

    public function show(Request $request, Project $project): Response
    {
        $this->authorize('view', $project);

        $rows = SiteStock::rows($project);
        $phases = $project->phases()->orderBy('id')->get(['id', 'name']);
        $consumedByPhase = SiteStock::consumedByPhase($project);

        return Inertia::render('Projects/Stock', [
            'project' => ['id' => $project->id, 'name' => $project->name],
            'rows' => $rows,
            'summary' => SiteStock::summary($project, $rows),
            'phases' => $phases->map(fn (ProjectPhase $phase) => [
                'id' => $phase->id,
                'name' => $phase->name,
                'consumed_value' => $consumedByPhase[$phase->id] ?? 0.0,
            ])->values(),
            'otherProjects' => Project::query()
                ->where('tenant_id', $project->tenant_id)
                ->whereKeyNot($project->id)
                ->where(fn ($query) => $query->whereNull('status')->orWhereNotIn('status', ['completed', 'cancelled']))
                ->orderBy('name')
                ->get(['id', 'name']),
            'movements' => SiteStockMovement::query()
                ->where('tenant_id', $project->tenant_id)
                ->where('project_id', $project->id)
                ->with(['material:id,name', 'phase:id,name', 'counterpartProject:id,name', 'creator:id,name'])
                ->orderByDesc('moved_on')
                ->orderByDesc('id')
                ->limit(self::HISTORY_LIMIT)
                ->get()
                ->map(fn (SiteStockMovement $movement) => [
                    'id' => $movement->id,
                    'date' => $movement->moved_on?->format('Y-m-d'),
                    'type' => $movement->type,
                    'type_label' => SiteStockMovement::$typeLabels[$movement->type] ?? $movement->type,
                    'material' => $movement->material?->name,
                    'unit' => $movement->unit,
                    'quantity' => (float) $movement->quantity,
                    'amount' => (float) $movement->amount_net,
                    'phase' => $movement->phase?->name,
                    'counterpart' => $movement->counterpartProject?->name,
                    'notes' => $movement->notes,
                    'by' => $movement->creator?->name,
                    'deletable' => ! $movement->isAutomatic(),
                ]),
            'canEdit' => $request->user()->can('update', $project),
            'today' => now('Europe/Bucharest')->toDateString(),
        ]);
    }

    public function consume(Request $request, Project $project): RedirectResponse
    {
        $this->authorize('update', $project);

        $data = $request->validate([
            'phase_id' => ['required', 'integer', Rule::exists('project_phases', 'id')->where('project_id', $project->id)],
            'date' => ['required', 'date'],
            'notes' => ['nullable', 'string', 'max:500'],
            'rows' => ['required', 'array', 'min:1'],
            'rows.*.material_id' => ['required', 'integer', Rule::exists('materials', 'id')->where('tenant_id', $project->tenant_id)],
            'rows.*.unit' => ['nullable', 'string', 'max:30'],
            'rows.*.quantity' => ['required', 'numeric', 'gt:0'],
        ], [
            'rows.required' => 'Adauga cel putin un material consumat.',
            'rows.*.quantity.gt' => 'Cantitatea trebuie sa fie mai mare ca 0.',
        ]);

        $phase = ProjectPhase::query()->findOrFail($data['phase_id']);
        $movements = SiteStock::consume($project, $phase, $data['date'], $data['rows'], $data['notes'] ?? null, $request->user()->id);

        return back()->with('success', 'Bon de consum salvat: ' . $movements->count() . ' ' . ($movements->count() === 1 ? 'material' : 'materiale') . ' pe etapa ' . $phase->name . '.');
    }

    public function move(Request $request, Project $project): RedirectResponse
    {
        $this->authorize('update', $project);

        $data = $request->validate([
            'type' => ['required', Rule::in(['return', 'transfer'])],
            'material_id' => ['required', 'integer', Rule::exists('materials', 'id')->where('tenant_id', $project->tenant_id)],
            'unit' => ['nullable', 'string', 'max:30'],
            'quantity' => ['required', 'numeric', 'gt:0'],
            'date' => ['required', 'date'],
            'target_project_id' => ['required_if:type,transfer', 'nullable', 'integer'],
            'notes' => ['nullable', 'string', 'max:500'],
        ], [
            'target_project_id.required_if' => 'Alege santierul catre care muti materialul.',
        ]);

        if ($data['type'] === 'transfer') {
            $target = Project::query()->where('tenant_id', $project->tenant_id)->findOrFail($data['target_project_id']);
            $this->authorize('update', $target);
            SiteStock::transfer($project, $target, (int) $data['material_id'], $data['unit'] ?? null, (float) $data['quantity'], $data['date'], $data['notes'] ?? null, $request->user()->id);

            return back()->with('success', 'Material transferat catre ' . $target->name . '. Costul lui a trecut pe acel proiect.');
        }

        SiteStock::returnMaterial($project, (int) $data['material_id'], $data['unit'] ?? null, (float) $data['quantity'], $data['date'], $data['notes'] ?? null, $request->user()->id);

        return back()->with('success', 'Retur inregistrat. Daca furnizorul emite factura storno, costul scade cand o importi.');
    }

    public function destroy(Request $request, Project $project, SiteStockMovement $movement): RedirectResponse
    {
        $this->authorize('update', $project);
        abort_unless((int) $movement->project_id === (int) $project->id, 404);

        if ($movement->isAutomatic()) {
            return back()->with('error', 'Intrarile din facturi se modifica din factura (proiect, anulare sau materialul liniei).');
        }

        SiteStock::deleteMovement($movement);

        return back()->with('success', 'Miscarea a fost stearsa.');
    }
}

<?php

namespace App\Http\Controllers;

use App\Models\Project;
use App\Models\SiteStaffPlan;
use App\Models\SiteStaffTimeEntry;
use App\Models\SiteStockMovement;
use App\Support\SiteStock;
use App\Support\TenantContext;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Pe santier azi: the site manager's phone screen. Today's timesheet for
 * every staff plan (people x hours) and the bon de consum, on one page.
 */
class SiteTodayController extends Controller
{
    public function index(Request $request): Response
    {
        $tenantId = TenantContext::id($request->user());

        $projects = Project::query()
            ->where('tenant_id', $tenantId)
            ->where(fn ($query) => $query->whereNull('status')->orWhereNotIn('status', ['completed', 'cancelled']))
            ->orderBy('name')
            ->get()
            ->filter(fn (Project $project) => $request->user()->can('view', $project))
            ->values();

        return Inertia::render('SiteToday/Index', [
            'projects' => $projects->map(fn (Project $project) => ['id' => $project->id, 'name' => $project->name, 'address' => $project->address]),
        ]);
    }

    public function show(Request $request, Project $project): Response
    {
        $this->authorize('view', $project);

        $date = $this->date($request);

        $plans = SiteStaffPlan::query()
            ->where('project_id', $project->id)
            ->with(['phase:id,name', 'team:id,name', 'contractor:id,name'])
            ->orderBy('id')
            ->get();

        $entries = SiteStaffTimeEntry::query()
            ->where('project_id', $project->id)
            ->whereDate('entry_date', $date)
            ->orderBy('id')
            ->get();

        $consumption = SiteStockMovement::query()
            ->where('tenant_id', $project->tenant_id)
            ->where('project_id', $project->id)
            ->where('type', SiteStockMovement::TYPE_CONSUMPTION)
            ->whereDate('moved_on', $date)
            ->with(['material:id,name', 'phase:id,name'])
            ->orderBy('id')
            ->get();

        return Inertia::render('SiteToday/Show', [
            'project' => ['id' => $project->id, 'name' => $project->name],
            'date' => $date->toDateString(),
            'isToday' => $date->isSameDay(now('Europe/Bucharest')),
            'plans' => $plans->map(fn (SiteStaffPlan $plan) => [
                'id' => $plan->id,
                'label' => trim(($plan->specialty ?: 'Personal') . ($plan->team?->name ? ' - ' . $plan->team->name : '') . ($plan->contractor?->name ? ' - ' . $plan->contractor->name : '')),
                'phase' => $plan->phase?->name,
                'headcount' => max(1, (int) ($plan->planned_headcount ?? 1)),
                'entries' => $entries->where('staff_plan_id', $plan->id)->map(fn (SiteStaffTimeEntry $entry) => [
                    'id' => $entry->id,
                    'hours' => (float) $entry->hours_worked,
                    'notes' => $entry->notes,
                ])->values(),
            ])->values(),
            'stock' => collect(SiteStock::rows($project))->map(fn (array $row) => [
                'key' => $row['material_id'] . '|' . $row['unit'],
                'material_id' => $row['material_id'],
                'unit' => $row['unit'],
                'material' => $row['material'],
                'on_site' => $row['on_site'],
            ])->values(),
            'phases' => $project->phases()->orderBy('id')->get(['id', 'name']),
            'consumption' => $consumption->map(fn (SiteStockMovement $movement) => [
                'id' => $movement->id,
                'material' => $movement->material?->name,
                'quantity' => -(float) $movement->quantity,
                'unit' => $movement->unit,
                'phase' => $movement->phase?->name,
            ])->values(),
            'canEdit' => $request->user()->can('update', $project),
        ]);
    }

    /**
     * Today's timesheet for several staff plans at once: people x hours.
     */
    public function storeTimesheet(Request $request, Project $project): RedirectResponse
    {
        $this->authorize('update', $project);

        $data = $request->validate([
            'date' => ['required', 'date', 'before_or_equal:tomorrow'],
            'rows' => ['required', 'array', 'min:1'],
            'rows.*.staff_plan_id' => ['required', 'integer', Rule::exists('site_staff_plans', 'id')->where('project_id', $project->id)],
            'rows.*.people' => ['required', 'integer', 'min:0', 'max:500'],
            'rows.*.hours' => ['required', 'numeric', 'min:0', 'max:24'],
        ]);

        $saved = 0;
        $total = 0.0;
        foreach ($data['rows'] as $row) {
            $hours = round((int) $row['people'] * (float) $row['hours'], 2);
            if ($hours <= 0) {
                continue;
            }

            SiteStaffTimeEntry::create([
                'tenant_id' => $project->tenant_id,
                'project_id' => $project->id,
                'staff_plan_id' => (int) $row['staff_plan_id'],
                'entry_date' => $data['date'],
                'hours_worked' => $hours,
                'notes' => $row['people'] . ' oameni x ' . rtrim(rtrim(number_format((float) $row['hours'], 1, '.', ''), '0'), '.') . ' h',
            ]);
            $saved++;
            $total += $hours;
        }

        if ($saved === 0) {
            return back()->with('error', 'Nu ai trecut ore la nicio echipa.');
        }

        return back()->with('success', 'Pontaj salvat: ' . rtrim(rtrim(number_format($total, 1, ',', '.'), '0'), ',') . ' ore.');
    }

    private function date(Request $request): Carbon
    {
        $value = $request->query('data');

        try {
            return $value ? Carbon::createFromFormat('Y-m-d', (string) $value)->startOfDay() : now('Europe/Bucharest')->startOfDay();
        } catch (\Throwable) {
            return now('Europe/Bucharest')->startOfDay();
        }
    }
}

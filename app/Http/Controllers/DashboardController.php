<?php

namespace App\Http\Controllers;

use App\Models\Contractor;
use App\Models\Defect;
use App\Models\Document;
use App\Models\Equipment;
use App\Models\Material;
use App\Models\PhaseTeamAssignment;
use App\Models\Project;
use App\Models\ProjectPhase;
use App\Models\QualityCheck;
use App\Models\Quote;
use App\Models\StageEquipment;
use App\Models\StageTask;
use App\Models\Task;
use App\Models\Team;
use App\Models\TeamMember;
use App\Notifications\OperationalReminderNotification;
use App\Support\DailyBriefingBuilder;
use App\Support\DemoScope;
use App\Support\TenantContext;
use Carbon\Carbon;
use Illuminate\Support\Facades\Schema;
use Inertia\Inertia;

/**
 * Main dashboard. Moved here unchanged from the closure that used to live
 * in routes/web.php, so it can be tested and extended (cost figures) like
 * any other controller.
 */
class DashboardController extends Controller
{
    public function index(): \Inertia\Response|\Illuminate\Http\RedirectResponse
    {
        $dashboardRequest = request();
        if (TenantContext::isPlatformAdmin($dashboardRequest->user())) {
            return redirect()->route('admin.index');
        }

        $today = now()->toDateString();
        $user = $dashboardRequest->user();
        $tenantId = TenantContext::id($user);

        $calendarWindow = $dashboardRequest->string('calendar_window')->toString();
        if (!in_array($calendarWindow, ['today', '7d', '30d'], true)) {
            $calendarWindow = 'today';
        }

        $windowStart = now()->startOfDay();
        $windowEnd = match ($calendarWindow) {
            '7d' => now()->copy()->addDays(6)->endOfDay(),
            '30d' => now()->copy()->addDays(29)->endOfDay(),
            default => now()->copy()->endOfDay(),
        };

        $windowStartDate = $windowStart->toDateString();
        $windowEndDate = $windowEnd->toDateString();

        $availableCalendarCategories = ['stages', 'tasks', 'subcontractors', 'equipment', 'documents', 'quality_checks'];
        $calendarCategories = collect(explode(',', $dashboardRequest->string('calendar_categories')->toString()))
            ->map(fn ($item) => trim((string) $item))
            ->filter()
            ->unique()
            ->values()
            ->all();
        $calendarCategories = array_values(array_intersect($availableCalendarCategories, $calendarCategories));
        if ($calendarCategories === []) {
            $calendarCategories = $availableCalendarCategories;
        }

        $activeTeamAssignmentsToday = PhaseTeamAssignment::query()
            ->with(['team:id,name', 'phase:id,project_id,name', 'phase.project:id,name'])
            ->whereHas('phase.project', fn ($query) => DemoScope::applyProjectScope($query, $user))
            ->where(function ($query) use ($today) {
                $query
                    ->whereBetween('start_date', [$today, $today])
                    ->orWhereBetween('end_date', [$today, $today])
                    ->orWhere(function ($inner) use ($today) {
                        $inner
                            ->where(function ($startQuery) use ($today) {
                                $startQuery->whereNull('start_date')->orWhereDate('start_date', '<=', $today);
                            })
                            ->where(function ($endQuery) use ($today) {
                                $endQuery->whereNull('end_date')->orWhereDate('end_date', '>=', $today);
                            });
                    });
            })
            ->get();

        $overloadedTeams = $activeTeamAssignmentsToday
            ->groupBy('team_id')
            ->map(function ($rows) {
                $first = $rows->first();
                $needed = (int) $rows->sum('workers_needed');
                $assigned = (int) $rows->sum('workers_assigned');
                $parallel = $rows->count();

                return [
                    'team_id' => (int) ($first->team_id ?? 0),
                    'name' => $first?->team?->name ?? 'Echipa',
                    'workers_needed' => $needed,
                    'workers_assigned' => $assigned,
                    'parallel_assignments' => $parallel,
                    'is_overloaded' => $assigned > $needed || $parallel > 1,
                ];
            })
            ->filter(fn ($item) => $item['is_overloaded'])
            ->sortByDesc('parallel_assignments')
            ->values();

        $subcontractorPhasesToday = ProjectPhase::query()
            ->with(['contractor:id,name,type', 'project:id,name'])
            ->whereHas('project', fn ($query) => DemoScope::applyProjectScope($query, $user))
            ->whereHas('contractor', fn ($query) => $query->whereIn('type', [Contractor::TYPE_SUBCONTRACTOR, Contractor::TYPE_PFA]))
            ->where(function ($query) use ($today) {
                $query
                    ->whereBetween('start_date', [$today, $today])
                    ->orWhereBetween('end_date', [$today, $today])
                    ->orWhere(function ($inner) use ($today) {
                        $inner
                            ->where(function ($startQuery) use ($today) {
                                $startQuery->whereNull('start_date')->orWhereDate('start_date', '<=', $today);
                            })
                            ->where(function ($endQuery) use ($today) {
                                $endQuery->whereNull('end_date')->orWhereDate('end_date', '>=', $today);
                            });
                    });
            })
            ->get(['id', 'project_id', 'name', 'contractor_id', 'start_date', 'end_date']);

        $parallelSubcontractors = $subcontractorPhasesToday
            ->groupBy('contractor_id')
            ->map(function ($rows) {
                $first = $rows->first();

                return [
                    'contractor_id' => (int) ($first->contractor_id ?? 0),
                    'name' => $first?->contractor?->name ?? 'Subcontractor',
                    'parallel_projects' => $rows->pluck('project_id')->unique()->count(),
                    'parallel_phases' => $rows->count(),
                ];
            })
            ->filter(fn ($item) => $item['parallel_projects'] > 1 || $item['parallel_phases'] > 1)
            ->sortByDesc('parallel_projects')
            ->values();

        $unavailableEquipment = Equipment::query()
            ->where('tenant_id', $tenantId)
            ->where('active', true)
            ->whereIn('availability_status', ['maintenance', 'unavailable'])
            ->orderBy('name')
            ->get(['id', 'name', 'availability_status']);

        $equipmentParallelReservations = StageEquipment::query()
            ->with(['equipment:id,name', 'phase.project:id,name'])
            ->whereHas('phase.project', fn ($query) => DemoScope::applyProjectScope($query, $user))
            ->where(function ($query) use ($today) {
                $query
                    ->whereBetween('usage_start', [$today, $today])
                    ->orWhereBetween('usage_end', [$today, $today])
                    ->orWhere(function ($inner) use ($today) {
                        $inner
                            ->where(function ($startQuery) use ($today) {
                                $startQuery->whereNull('usage_start')->orWhereDate('usage_start', '<=', $today);
                            })
                            ->where(function ($endQuery) use ($today) {
                                $endQuery->whereNull('usage_end')->orWhereDate('usage_end', '>=', $today);
                            });
                    });
            })
            ->get()
            ->groupBy('equipment_id')
            ->map(function ($rows) {
                $first = $rows->first();

                return [
                    'equipment_id' => (int) ($first->equipment_id ?? 0),
                    'name' => $first?->equipment?->name ?? 'Utilaj',
                    'parallel_reservations' => $rows->count(),
                ];
            })
            ->filter(fn ($item) => $item['parallel_reservations'] > 1)
            ->sortByDesc('parallel_reservations')
            ->values();

        $materialsStockColumnsAvailable = Schema::hasColumns('materials', ['stock_quantity', 'min_stock_quantity']);
        $lowStockMaterials = collect();

        if ($materialsStockColumnsAvailable) {
            $lowStockMaterials = Material::query()
                ->where('tenant_id', $tenantId)
                ->where('active', true)
                ->whereNotNull('stock_quantity')
                ->whereNotNull('min_stock_quantity')
                ->whereRaw('stock_quantity <= min_stock_quantity')
                ->orderBy('name')
                ->get(['id', 'name', 'unit', 'stock_quantity', 'min_stock_quantity']);
        }

        $teamHourlyRates = TeamMember::query()
            ->selectRaw('team_id, AVG(hourly_rate) as avg_rate')
            ->whereNotNull('hourly_rate')
            ->groupBy('team_id')
            ->pluck('avg_rate', 'team_id');

        $equipmentDailyCost = (float) StageEquipment::query()
            ->whereHas('phase.project', fn ($query) => DemoScope::applyProjectScope($query, $user))
            ->where(function ($query) use ($today) {
                $query
                    ->whereBetween('usage_start', [$today, $today])
                    ->orWhereBetween('usage_end', [$today, $today])
                    ->orWhere(function ($inner) use ($today) {
                        $inner
                            ->where(function ($startQuery) use ($today) {
                                $startQuery->whereNull('usage_start')->orWhereDate('usage_start', '<=', $today);
                            })
                            ->where(function ($endQuery) use ($today) {
                                $endQuery->whereNull('usage_end')->orWhereDate('usage_end', '>=', $today);
                            });
                    });
            })
            ->with('equipment:id,cost_per_hour')
            ->get()
            ->sum(function (StageEquipment $reservation) {
                return (float) ($reservation->equipment?->cost_per_hour ?? 0)
                    * max(1, (int) $reservation->quantity)
                    * 8;
            });

        $teamDailyCost = (float) $activeTeamAssignmentsToday->sum(function (PhaseTeamAssignment $assignment) use ($teamHourlyRates) {
            $workersAssigned = max(1, (int) ($assignment->workers_assigned ?: $assignment->workers_needed));
            $avgRate = (float) ($teamHourlyRates[$assignment->team_id] ?? 85);

            return $workersAssigned * $avgRate * 8;
        });

        $subcontractorCostByPhase = Document::query()
            ->with(['stage:id,name,project_id', 'stage.project:id,name', 'contractor:id,name,type'])
            ->whereHas('project', fn ($query) => DemoScope::applyProjectScope($query, $user))
            ->whereHas('contractor', fn ($query) => $query->whereIn('type', [Contractor::TYPE_SUBCONTRACTOR, Contractor::TYPE_PFA]))
            ->whereNotNull('stage_id')
            ->whereIn('type', \App\Support\ProjectCostCalculator::COST_DOCUMENT_TYPES)
            ->where(fn ($query) => $query->whereNull('payment_status')->orWhere('payment_status', '!=', 'cancelled'))
            ->get(['id', 'stage_id', 'contractor_id', 'type', 'amount', 'type_data'])
            ->groupBy('stage_id')
            ->map(function ($rows) {
                $first = $rows->first();

                return [
                    'stage_id' => (int) ($first->stage_id ?? 0),
                    'stage_name' => $first?->stage?->name ?? 'Etapa',
                    'project_name' => $first?->stage?->project?->name ?? null,
                    'contractors' => $rows
                        ->map(fn (Document $document) => $document->contractor?->name)
                        ->filter()
                        ->unique()
                        ->values(),
                    'total_cost' => round((float) $rows->sum(fn (Document $document) => \App\Support\ProjectCostCalculator::documentNetAmount($document)), 2),
                ];
            })
            ->sortByDesc('total_cost')
            ->values();

        $resourceAlerts = collect();

        foreach ($overloadedTeams->take(3) as $teamAlert) {
            $resourceAlerts->push([
                'event' => 'team_overloaded',
                'title' => 'Echipa supraincarcata',
                'message' => sprintf('Echipa %s este supraincarcata azi.', $teamAlert['name']),
                'entity_type' => 'team',
                'entity_id' => $teamAlert['team_id'],
                'project_id' => null,
                'project_name' => null,
                'url' => route('team-calendar.index', ['start_date' => $today, 'end_date' => $today, 'team_id' => $teamAlert['team_id']]),
                'severity' => 'high',
            ]);
        }

        foreach ($equipmentParallelReservations->take(3) as $equipmentAlert) {
            $resourceAlerts->push([
                'event' => 'equipment_parallel',
                'title' => 'Utilaj rezervat in paralel',
                'message' => sprintf('%s este rezervat in paralel.', $equipmentAlert['name']),
                'entity_type' => 'equipment',
                'entity_id' => $equipmentAlert['equipment_id'],
                'project_id' => null,
                'project_name' => null,
                'url' => route('equipment-calendar.index', ['start_date' => $today, 'end_date' => $today, 'equipment_id' => $equipmentAlert['equipment_id']]),
                'severity' => 'high',
            ]);
        }

        foreach ($lowStockMaterials->take(3) as $materialAlert) {
            $resourceAlerts->push([
                'event' => 'material_low_stock',
                'title' => 'Material cu stoc scazut',
                'message' => sprintf('%s are stoc sub pragul minim.', $materialAlert->name),
                'entity_type' => 'material',
                'entity_id' => $materialAlert->id,
                'project_id' => null,
                'project_name' => null,
                'url' => route('materials.index'),
                'severity' => 'medium',
            ]);
        }

        foreach ($parallelSubcontractors->take(3) as $subcontractorAlert) {
            $resourceAlerts->push([
                'event' => 'subcontractor_parallel',
                'title' => 'Subcontractor in paralel',
                'message' => sprintf('%s ruleaza simultan pe mai multe proiecte.', $subcontractorAlert['name']),
                'entity_type' => 'contractor',
                'entity_id' => $subcontractorAlert['contractor_id'],
                'project_id' => null,
                'project_name' => null,
                'url' => route('contractors.index'),
                'severity' => 'medium',
            ]);
        }

        foreach ($resourceAlerts as $alert) {
            $alreadySent = $user->notifications()
                ->where('created_at', '>=', now()->startOfDay())
                ->where('data', 'like', '%"event":"' . $alert['event'] . '"%')
                ->where('data', 'like', '%"entity_id":' . (int) $alert['entity_id'] . '%')
                ->exists();

            if (! $alreadySent) {
                $user->notify(new OperationalReminderNotification(
                    $alert['event'],
                    $alert['title'],
                    $alert['message'],
                    $alert['entity_type'],
                    (int) $alert['entity_id'],
                    $alert['project_id'],
                    $alert['project_name'],
                    $alert['url'],
                    $alert['severity'],
                ));
            }
        }

        $dailyBriefingSummary = DemoScope::applyProjectScope(Project::query(), $user)
            ->where('status', 'active')
            ->take(15)
            ->get(['id', 'name'])
            ->map(fn (Project $briefingProject) => [
                'project_id' => $briefingProject->id,
                'project_name' => $briefingProject->name,
                'blockers_count' => count(DailyBriefingBuilder::build($briefingProject)['blockers']),
            ])
            ->filter(fn (array $row) => $row['blockers_count'] > 0)
            ->sortByDesc('blockers_count')
            ->values();

        return Inertia::render('Dashboard', [
            'stats' => [
                'activeProjects' => DemoScope::applyProjectScope(Project::query(), $user)
                    ->where('status', 'active')
                    ->count(),
                'teams'   => Team::where('tenant_id', $tenantId)
                    ->when(DemoScope::isDemoUser($user), fn ($query) => $query->where('leader_id', $user->id))
                    ->where('active', true)
                    ->count(),
                'quotes'  => Quote::query()
                    ->whereIn('status', ['sent', 'accepted'])
                    ->whereHas('project', fn ($q) => DemoScope::applyProjectScope($q, $user))
                    ->count(),
                'defects' => Defect::query()
                    ->whereIn('status', ['open', 'in_progress'])
                    ->whereHas('project', fn ($q) => DemoScope::applyProjectScope($q, $user))
                    ->count(),
                'overdueTasks' => Task::where('tenant_id', $tenantId)
                    ->whereIn('status', ['todo', 'in_progress'])
                    ->whereDate('deadline', '<', $today)
                    ->whereHas('project', fn ($q) => DemoScope::applyProjectScope($q, $user))
                    ->count(),
                'delayedPhases' => ProjectPhase::whereIn('status', ['pending', 'in_progress'])
                    ->whereNotNull('end_date')
                    ->whereDate('end_date', '<', $today)
                    ->whereHas('project', fn ($q) => DemoScope::applyProjectScope($q, $user))
                    ->count(),
                'avgProgress' => (int) round(ProjectPhase::whereHas('project', fn ($q) => DemoScope::applyProjectScope($q, $user))
                    ->avg('progress_pct') ?? 0),
                'estimatedEquipmentCost' => (float) StageEquipment::query()
                    ->whereHas('phase.project', fn ($q) => DemoScope::applyProjectScope($q, $user))
                    ->with('equipment:id,cost_per_hour')
                    ->get()
                    ->sum(function (StageEquipment $reservation) {
                        $dailyHours = 8;
                        $days = 1;

                        if ($reservation->usage_start && $reservation->usage_end) {
                            $days = Carbon::parse($reservation->usage_start)
                                ->diffInDays(Carbon::parse($reservation->usage_end)) + 1;
                        }

                        return (float) ($reservation->equipment?->cost_per_hour ?? 0)
                            * max(1, (int) $reservation->quantity)
                            * max(1, $days)
                            * $dailyHours;
                    }),
                'documentsUnpaidCount' => Document::query()
                    ->whereIn('payment_status', ['unpaid', 'partial'])
                    ->whereHas('project', fn ($q) => DemoScope::applyProjectScope($q, $user))
                    ->count(),
                'documentsUnpaidAmount' => (float) Document::query()
                    ->whereIn('payment_status', ['unpaid', 'partial'])
                    ->whereHas('project', fn ($q) => DemoScope::applyProjectScope($q, $user))
                    ->sum('amount'),
                'documentsOverdueInvoices' => Document::query()
                    ->where('type', 'invoice')
                    ->where('payment_status', 'unpaid')
                    ->whereDate('issued_at', '<=', now()->subDays(30)->toDateString())
                    ->whereHas('project', fn ($q) => DemoScope::applyProjectScope($q, $user))
                    ->count(),
                'stageTasksOpen' => StageTask::query()
                    ->whereIn('status', ['todo', 'in_progress', 'blocked'])
                    ->whereHas('stage.project', fn ($q) => DemoScope::applyProjectScope($q, $user))
                    ->count(),
                'overloadedTeamsCount' => $overloadedTeams->count(),
                'parallelSubcontractorsCount' => $parallelSubcontractors->count(),
                'unavailableEquipmentCount' => $unavailableEquipment->count(),
                'lowStockMaterialsCount' => $lowStockMaterials->count(),
                'equipmentDailyCost' => $equipmentDailyCost,
                'teamDailyCost' => $teamDailyCost,
                'subcontractorDailyCost' => (float) $subcontractorCostByPhase->sum('total_cost'),
            ],
            'resourceDashboard' => [
                'overloadedTeams' => $overloadedTeams->take(5)->values(),
                'parallelSubcontractors' => $parallelSubcontractors->take(5)->values(),
                'unavailableEquipment' => $unavailableEquipment->take(5)->values(),
                'lowStockMaterials' => $lowStockMaterials->take(5)->values(),
            ],
            'realtimeCosts' => [
                'equipment_daily_cost' => $equipmentDailyCost,
                'team_daily_cost' => $teamDailyCost,
                'subcontractor_cost_by_phase' => $subcontractorCostByPhase->take(6)->values(),
            ],
            'resourceAlerts' => $resourceAlerts->values(),
            'dailyBriefingSummary' => $dailyBriefingSummary,
            'recentProjects' => DemoScope::applyProjectScope(Project::query()->with('client'), $user)
                ->latest()
                ->take(5)
                ->get(['id', 'name', 'status', 'client_id']),
            'todayTasks' => Task::with(['project:id,name'])
                ->where('tenant_id', $tenantId)
                ->whereDate('deadline', $today)
                ->whereIn('status', ['todo', 'in_progress'])
                ->whereHas('project', fn ($q) => DemoScope::applyProjectScope($q, $user))
                ->orderByRaw("CASE WHEN priority = 'high' THEN 1 WHEN priority = 'medium' THEN 2 WHEN priority = 'low' THEN 3 ELSE 4 END")
                ->take(6)
                ->get(['id', 'project_id', 'title', 'status', 'priority', 'deadline']),
            'todayCalendar' => (function () use ($today, $user, $calendarWindow, $calendarCategories, $windowStart, $windowEnd, $windowStartDate, $windowEndDate) {
                $stages = ProjectPhase::query()
                    ->with(['project:id,name'])
                    ->whereIn('status', ['pending', 'in_progress'])
                    ->where(function ($query) use ($windowStartDate, $windowEndDate) {
                        $query
                            ->whereBetween('start_date', [$windowStartDate, $windowEndDate])
                            ->orWhereBetween('end_date', [$windowStartDate, $windowEndDate])
                            ->orWhere(function ($inner) use ($windowStartDate, $windowEndDate) {
                                $inner
                                    ->where(function ($startQuery) use ($windowEndDate) {
                                        $startQuery->whereNull('start_date')->orWhereDate('start_date', '<=', $windowEndDate);
                                    })
                                    ->where(function ($endQuery) use ($windowStartDate) {
                                        $endQuery->whereNull('end_date')->orWhereDate('end_date', '>=', $windowStartDate);
                                    });
                            });
                    })
                    ->whereHas('project', fn ($q) => DemoScope::applyProjectScope($q, $user))
                    ->orderByRaw("CASE WHEN status = 'in_progress' THEN 1 ELSE 2 END")
                    ->orderBy('start_date')
                    ->take(6)
                    ->get(['id', 'project_id', 'name', 'status', 'start_date', 'end_date'])
                    ->map(fn (ProjectPhase $phase) => [
                        'id' => $phase->id,
                        'title' => $phase->name,
                        'project_name' => $phase->project?->name,
                        'status' => $phase->status,
                        'start_date' => optional($phase->start_date)->format('Y-m-d'),
                        'end_date' => optional($phase->end_date)->format('Y-m-d'),
                        'risk' => $phase->status === 'pending'
                            && !empty($phase->start_date)
                            && Carbon::parse($phase->start_date)->lt(now()->startOfDay()),
                        'criticality' => ($phase->status === 'pending'
                            && !empty($phase->start_date)
                            && Carbon::parse($phase->start_date)->lt(now()->startOfDay())) ? 'high' : 'normal',
                        'url' => route('projects.show', ['project' => $phase->project_id]) . '#phase-' . $phase->id,
                    ])
                    ->values();

                $tasks = StageTask::query()
                    ->with(['stage:id,name,project_id', 'stage.project:id,name'])
                    ->whereBetween('deadline', [$windowStart, $windowEnd])
                    ->whereIn('status', ['todo', 'in_progress', 'blocked'])
                    ->whereHas('stage.project', fn ($q) => DemoScope::applyProjectScope($q, $user))
                    ->orderByRaw("CASE WHEN status = 'blocked' THEN 1 WHEN status = 'in_progress' THEN 2 ELSE 3 END")
                    ->take(6)
                    ->get(['id', 'stage_id', 'title', 'status', 'deadline'])
                    ->map(fn (StageTask $task) => [
                        'id' => $task->id,
                        'title' => $task->title,
                        'project_name' => $task->stage?->project?->name,
                        'stage_name' => $task->stage?->name,
                        'status' => $task->status,
                        'deadline' => optional($task->deadline)->format('Y-m-d H:i'),
                        'risk' => $task->status === 'blocked',
                        'criticality' => $task->status === 'blocked' ? 'high' : ($task->status === 'in_progress' ? 'medium' : 'normal'),
                        'url' => route('stage-tasks.edit', ['stage_task' => $task->id]),
                    ])
                    ->values();

                $equipment = StageEquipment::query()
                    ->with(['equipment:id,name', 'phase:id,name,project_id', 'phase.project:id,name'])
                    ->where(function ($query) use ($windowStartDate, $windowEndDate) {
                        $query
                            ->whereBetween('usage_start', [$windowStartDate, $windowEndDate])
                            ->orWhereBetween('usage_end', [$windowStartDate, $windowEndDate])
                            ->orWhere(function ($inner) use ($windowStartDate, $windowEndDate) {
                                $inner
                                    ->where(function ($startQuery) use ($windowEndDate) {
                                        $startQuery->whereNull('usage_start')->orWhereDate('usage_start', '<=', $windowEndDate);
                                    })
                                    ->where(function ($endQuery) use ($windowStartDate) {
                                        $endQuery->whereNull('usage_end')->orWhereDate('usage_end', '>=', $windowStartDate);
                                    });
                            });
                    })
                    ->whereHas('phase.project', fn ($q) => DemoScope::applyProjectScope($q, $user))
                    ->orderBy('usage_start')
                    ->take(6)
                    ->get(['id', 'stage_id', 'equipment_id', 'quantity', 'usage_start', 'usage_end'])
                    ->map(fn (StageEquipment $reservation) => [
                        'id' => $reservation->id,
                        'title' => $reservation->equipment?->name,
                        'equipment_id' => $reservation->equipment_id,
                        'project_name' => $reservation->phase?->project?->name,
                        'stage_name' => $reservation->phase?->name,
                        'time_range' => trim((optional($reservation->usage_start)->format('Y-m-d') ?? '-') . ' - ' . (optional($reservation->usage_end)->format('Y-m-d') ?? '-')),
                        'quantity' => (int) $reservation->quantity,
                        'risk' => ($reservation->equipment?->availability_status ?? 'available') !== 'available',
                        'criticality' => (($reservation->equipment?->availability_status ?? 'available') !== 'available') ? 'high' : 'normal',
                        'url' => route('equipment-calendar.index', [
                            'equipment_id' => $reservation->equipment_id,
                            'start_date' => $windowStartDate,
                            'end_date' => $windowEndDate,
                        ]),
                    ])
                    ->values();

                $subcontractors = ProjectPhase::query()
                    ->with(['project:id,name', 'contractor:id,name,type'])
                    ->whereHas('project', fn ($q) => DemoScope::applyProjectScope($q, $user))
                    ->whereHas('contractor', fn ($q) => $q->whereIn('type', ['subcontractor', 'pfa']))
                    ->where(function ($query) use ($windowStartDate, $windowEndDate) {
                        $query
                            ->whereBetween('start_date', [$windowStartDate, $windowEndDate])
                            ->orWhereBetween('end_date', [$windowStartDate, $windowEndDate])
                            ->orWhere(function ($inner) use ($windowStartDate, $windowEndDate) {
                                $inner
                                    ->where(function ($startQuery) use ($windowEndDate) {
                                        $startQuery->whereNull('start_date')->orWhereDate('start_date', '<=', $windowEndDate);
                                    })
                                    ->where(function ($endQuery) use ($windowStartDate) {
                                        $endQuery->whereNull('end_date')->orWhereDate('end_date', '>=', $windowStartDate);
                                    });
                            });
                    })
                    ->orderBy('start_date')
                    ->take(6)
                    ->get(['id', 'project_id', 'name', 'contractor_id', 'status', 'start_date', 'end_date'])
                    ->map(fn (ProjectPhase $phase) => [
                        'id' => $phase->id,
                        'title' => $phase->contractor?->name,
                        'contractor_id' => $phase->contractor_id,
                        'project_name' => $phase->project?->name,
                        'stage_name' => $phase->name,
                        'status' => $phase->status,
                        'window' => trim((optional($phase->start_date)->format('Y-m-d') ?? '-') . ' - ' . (optional($phase->end_date)->format('Y-m-d') ?? '-')),
                        'risk' => $phase->status === 'pending'
                            && !empty($phase->start_date)
                            && Carbon::parse($phase->start_date)->lt(now()->startOfDay()),
                        'criticality' => ($phase->status === 'pending'
                            && !empty($phase->start_date)
                            && Carbon::parse($phase->start_date)->lt(now()->startOfDay())) ? 'high' : 'normal',
                        'url' => $phase->contractor_id ? route('contractors.edit', ['contractor' => $phase->contractor_id]) : route('contractors.index'),
                    ])
                    ->values();

                $documents = Document::query()
                    ->with(['project:id,name', 'stage:id,name'])
                    ->whereIn('payment_status', ['unpaid', 'partial'])
                    ->whereBetween('issued_at', [$windowStartDate, $windowEndDate])
                    ->whereHas('project', fn ($q) => DemoScope::applyProjectScope($q, $user))
                    ->orderByDesc('amount')
                    ->take(6)
                    ->get(['id', 'project_id', 'stage_id', 'title', 'amount', 'payment_status', 'issued_at'])
                    ->map(fn (Document $document) => [
                        'id' => $document->id,
                        'title' => $document->title,
                        'project_name' => $document->project?->name,
                        'stage_name' => $document->stage?->name,
                        'amount' => (float) $document->amount,
                        'issued_at' => optional($document->issued_at)->format('Y-m-d'),
                        'payment_status' => $document->payment_status,
                        'risk' => in_array($document->payment_status, ['unpaid', 'partial'], true),
                        'criticality' => in_array($document->payment_status, ['unpaid', 'partial'], true) ? 'medium' : 'normal',
                        'url' => route('documents.edit', ['document' => $document->id]),
                    ])
                    ->values();

                $quality = QualityCheck::query()
                    ->with(['project:id,name', 'phase:id,name'])
                    ->whereIn('status', ['pending', 'in_progress'])
                    ->whereBetween('planned_at', [$windowStart, $windowEnd])
                    ->whereHas('project', fn ($q) => DemoScope::applyProjectScope($q, $user))
                    ->orderBy('planned_at')
                    ->take(6)
                    ->get(['id', 'project_id', 'phase_id', 'title', 'status', 'planned_at'])
                    ->map(fn (QualityCheck $check) => [
                        'id' => $check->id,
                        'title' => $check->title,
                        'project_name' => $check->project?->name,
                        'stage_name' => $check->phase?->name,
                        'status' => $check->status,
                        'planned_at' => optional($check->planned_at)->format('Y-m-d H:i'),
                        'risk' => $check->status === 'pending',
                        'criticality' => $check->status === 'pending' ? 'medium' : 'normal',
                        'url' => route('quality-checks.edit', ['quality_check' => $check->id]),
                    ])
                    ->values();

                if (!in_array('stages', $calendarCategories, true)) {
                    $stages = collect();
                }

                if (!in_array('tasks', $calendarCategories, true)) {
                    $tasks = collect();
                }

                if (!in_array('equipment', $calendarCategories, true)) {
                    $equipment = collect();
                }

                if (!in_array('subcontractors', $calendarCategories, true)) {
                    $subcontractors = collect();
                }

                if (!in_array('documents', $calendarCategories, true)) {
                    $documents = collect();
                }

                if (!in_array('quality_checks', $calendarCategories, true)) {
                    $quality = collect();
                }

                $blockedByStage = StageTask::query()
                    ->whereIn('stage_id', $stages->pluck('id')->filter()->values())
                    ->where('status', 'blocked')
                    ->selectRaw('stage_id, COUNT(*) as blocked_count')
                    ->groupBy('stage_id')
                    ->pluck('blocked_count', 'stage_id');

                $equipmentCoverageByStage = StageEquipment::query()
                    ->whereIn('stage_id', $stages->pluck('id')->filter()->values())
                    ->whereNotNull('usage_end')
                    ->selectRaw('stage_id, MAX(usage_end) as last_usage_end')
                    ->groupBy('stage_id')
                    ->pluck('last_usage_end', 'stage_id');

                $stageDelayPredictions = $stages
                    ->map(function (array $stage) use ($blockedByStage, $equipmentCoverageByStage) {
                        $score = 6;
                        $reasons = [];
                        $factors = [];

                        $blockedCount = (int) ($blockedByStage[$stage['id']] ?? 0);
                        if ($blockedCount > 0) {
                            $factorScore = min(20, $blockedCount * 7);
                            $score += $factorScore;
                            $reasons[] = $blockedCount . ' taskuri blocate';
                            $factors[] = [
                                'label' => 'Taskuri blocate',
                                'impact' => '+' . $factorScore,
                                'detail' => $blockedCount . ' in etapa',
                            ];
                        }

                        $phaseEnd = $stage['end_date'] ?? null;
                        $equipmentEnd = $equipmentCoverageByStage[$stage['id']] ?? null;
                        if ($phaseEnd && $equipmentEnd && Carbon::parse($equipmentEnd)->lt(Carbon::parse($phaseEnd))) {
                            $score += 12;
                            $reasons[] = 'utilaj rezervat doar pana la ' . Carbon::parse($equipmentEnd)->format('d.m');
                            $factors[] = [
                                'label' => 'Acoperire utilaje',
                                'impact' => '+12',
                                'detail' => 'rezervare pana la ' . Carbon::parse($equipmentEnd)->format('d.m'),
                            ];
                        }

                        if (($stage['status'] ?? '') === 'pending' && !empty($stage['start_date']) && Carbon::parse($stage['start_date'])->lt(now()->startOfDay())) {
                            $score += 10;
                            $reasons[] = 'start intarziat';
                            $factors[] = [
                                'label' => 'Start etapa',
                                'impact' => '+10',
                                'detail' => 'data start depasita',
                            ];
                        }

                        if ($factors === []) {
                            $factors[] = [
                                'label' => 'Semnal preventiv',
                                'impact' => '+6',
                                'detail' => 'fara incidente majore',
                            ];
                        }

                        return [
                            'id' => $stage['id'],
                            'title' => $stage['title'],
                            'project_name' => $stage['project_name'],
                            'risk_pct' => min(95, $score),
                            'reason' => $reasons !== [] ? implode('; ', $reasons) : 'monitorizare preventiva',
                            'factors' => $factors,
                            'url' => $stage['url'] ?? route('wbs.index'),
                        ];
                    })
                    ->sortByDesc('risk_pct')
                    ->take(3)
                    ->values();

                $stageCostById = Document::query()
                    ->whereIn('stage_id', $stages->pluck('id')->filter()->values())
                    ->selectRaw('stage_id, SUM(amount) as total_amount')
                    ->groupBy('stage_id')
                    ->pluck('total_amount', 'stage_id');

                $avgStageCost = max(1, (float) collect($stageCostById)->avg());

                $budgetPredictions = $stages
                    ->map(function (array $stage) use ($stageCostById, $avgStageCost) {
                        $currentCost = (float) ($stageCostById[$stage['id']] ?? 0);
                        if ($currentCost <= 0) {
                            return null;
                        }

                        $ratio = $currentCost / $avgStageCost;
                        $riskPct = (int) min(90, max(5, round(($ratio - 0.8) * 25)));

                        $factors = [
                            [
                                'label' => 'Cost etapa vs medie',
                                'impact' => number_format($ratio, 2) . 'x',
                                'detail' => 'cost curent ' . number_format($currentCost, 0),
                            ],
                            [
                                'label' => 'Formula risc',
                                'impact' => $riskPct . '%',
                                'detail' => 'bazata pe raport cost/medie',
                            ],
                        ];

                        return [
                            'id' => $stage['id'],
                            'title' => $stage['title'],
                            'project_name' => $stage['project_name'],
                            'risk_pct' => $riskPct,
                            'reason' => 'cost documentat peste media etapelor (materiale scumpe)',
                            'factors' => $factors,
                            'url' => $stage['url'] ?? route('wbs.index'),
                        ];
                    })
                    ->filter()
                    ->sortByDesc('risk_pct')
                    ->take(3)
                    ->values();

                $subcontractorLoadMap = ProjectPhase::query()
                    ->whereIn('contractor_id', $subcontractors->pluck('contractor_id')->filter()->values())
                    ->where(function ($query) use ($windowStartDate, $windowEndDate) {
                        $query
                            ->whereBetween('start_date', [$windowStartDate, $windowEndDate])
                            ->orWhereBetween('end_date', [$windowStartDate, $windowEndDate])
                            ->orWhere(function ($inner) use ($windowStartDate, $windowEndDate) {
                                $inner
                                    ->where(function ($startQuery) use ($windowEndDate) {
                                        $startQuery->whereNull('start_date')->orWhereDate('start_date', '<=', $windowEndDate);
                                    })
                                    ->where(function ($endQuery) use ($windowStartDate) {
                                        $endQuery->whereNull('end_date')->orWhereDate('end_date', '>=', $windowStartDate);
                                    });
                            });
                    })
                    ->selectRaw('contractor_id, COUNT(*) as active_assignments')
                    ->groupBy('contractor_id')
                    ->pluck('active_assignments', 'contractor_id');

                $subcontractorPredictions = $subcontractors
                    ->map(function (array $sub) use ($subcontractorLoadMap) {
                        $parallelProjects = (int) ($subcontractorLoadMap[$sub['contractor_id']] ?? 0);
                        $riskPct = (int) min(90, max(8, ($parallelProjects * 11)));

                        $factors = [
                            [
                                'label' => 'Proiecte paralele',
                                'impact' => (string) $parallelProjects,
                                'detail' => 'alocari simultane active',
                            ],
                            [
                                'label' => 'Formula risc',
                                'impact' => $riskPct . '%',
                                'detail' => '11% per proiect paralel',
                            ],
                        ];

                        return [
                            'id' => $sub['id'],
                            'title' => $sub['title'],
                            'project_name' => $sub['project_name'],
                            'parallel_projects' => $parallelProjects,
                            'risk_pct' => $riskPct,
                            'reason' => $parallelProjects . ' proiecte paralele',
                            'factors' => $factors,
                            'url' => $sub['url'] ?? route('contractors.index'),
                        ];
                    })
                    ->sortByDesc('risk_pct')
                    ->take(3)
                    ->values();

                $riskCount = collect([$stages, $tasks, $equipment, $subcontractors, $documents, $quality])
                    ->flatten(1)
                    ->filter(fn ($item) => (bool) ($item['risk'] ?? false))
                    ->count();

                $stageRiskRate = $stages->count() > 0 ? $stages->where('criticality', 'high')->count() / $stages->count() : 0;
                $taskRiskRate = $tasks->count() > 0 ? $tasks->where('criticality', 'high')->count() / $tasks->count() : 0;
                $equipmentRiskRate = $equipment->count() > 0 ? $equipment->where('criticality', 'high')->count() / $equipment->count() : 0;
                $subcontractorRiskRate = $subcontractors->count() > 0 ? $subcontractors->where('criticality', 'high')->count() / $subcontractors->count() : 0;
                $documentRiskRate = $documents->count() > 0 ? $documents->where('criticality', 'medium')->count() / $documents->count() : 0;

                $riskScore = (int) round((
                    ($stageRiskRate * 0.28)
                    + ($taskRiskRate * 0.24)
                    + ($equipmentRiskRate * 0.18)
                    + ($subcontractorRiskRate * 0.14)
                    + ($documentRiskRate * 0.16)
                ) * 100);

                $riskLevel = $riskScore >= 60 ? 'high' : ($riskScore >= 35 ? 'medium' : 'low');

                $totalEvents = $stages->count() + $tasks->count() + $equipment->count() + $subcontractors->count() + $documents->count() + $quality->count();

                $loadLevel = $totalEvents >= 8 ? 'critical' : ($totalEvents >= 4 ? 'normal' : 'light');

                $loadLabel = $loadLevel === 'critical'
                    ? 'Zi critica'
                    : ($loadLevel === 'normal' ? 'Zi normala' : 'Zi lejera');

                return [
                    'date' => now()->isoFormat('D MMMM YYYY'),
                    'window' => $calendarWindow,
                    'categories' => $calendarCategories,
                    'total_events' => $totalEvents,
                    'risk_events' => $riskCount,
                    'stages' => $stages,
                    'tasks' => $tasks,
                    'equipment' => $equipment,
                    'subcontractors' => $subcontractors,
                    'documents' => $documents,
                    'quality_checks' => $quality,
                    'load' => [
                        'level' => $loadLevel,
                        'label' => $loadLabel,
                        'max' => 12,
                        'value' => $totalEvents,
                    ],
                    'risk' => [
                        'score' => $riskScore,
                        'level' => $riskLevel,
                        'blocked_tasks' => $tasks->where('status', 'blocked')->count(),
                        'risky_stages' => $stages->where('criticality', 'high')->count(),
                        'unpaid_documents' => $documents->whereIn('payment_status', ['unpaid', 'partial'])->count(),
                        'predictive' => [
                            'stage_delay' => $stageDelayPredictions,
                            'budget_overrun' => $budgetPredictions,
                            'subcontractor' => $subcontractorPredictions,
                        ],
                    ],
                ];
            })(),
            'delayedPhases' => ProjectPhase::with(['project:id,name'])
                ->whereIn('status', ['pending', 'in_progress'])
                ->whereNotNull('end_date')
                ->whereDate('end_date', '<', $today)
                ->whereHas('project', fn ($q) => DemoScope::applyProjectScope($q, $user))
                ->orderBy('end_date')
                ->take(6)
                ->get(['id', 'project_id', 'name', 'status', 'end_date']),
            'openDefects' => Defect::with(['project:id,name'])
                ->where('tenant_id', $tenantId)
                ->whereIn('status', ['open', 'in_progress'])
                ->whereHas('project', fn ($q) => DemoScope::applyProjectScope($q, $user))
                ->orderByRaw("CASE WHEN priority = 'high' THEN 1 WHEN priority = 'medium' THEN 2 WHEN priority = 'low' THEN 3 ELSE 4 END")
                ->orderBy('due_date')
                ->take(6)
                ->get(['id', 'project_id', 'title', 'status', 'priority', 'due_date']),
            'stagePlanVsReal' => ProjectPhase::query()
                ->whereHas('project', fn ($q) => DemoScope::applyProjectScope($q, $user))
                ->with([
                    'project:id,name',
                    'stageReports' => fn ($q) => $q->orderByDesc('report_date')->orderByDesc('id')->limit(1),
                ])
                ->withSum('documents as documented_cost', 'amount')
                ->orderByDesc('updated_at')
                ->take(8)
                ->get(['id', 'project_id', 'name', 'status', 'progress_pct'])
                ->map(function (ProjectPhase $phase) {
                    $latestReport = $phase->stageReports->first();
                    $planned = (int) ($phase->progress_pct ?? 0);
                    $actual = $latestReport ? (int) $latestReport->progress_pct : $planned;

                    return [
                        'id' => $phase->id,
                        'project_name' => $phase->project?->name,
                        'stage_name' => $phase->name,
                        'status' => $phase->status,
                        'planned_progress' => $planned,
                        'actual_progress' => $actual,
                        'progress_delta' => $actual - $planned,
                        'documented_cost' => (float) ($phase->documented_cost ?? 0),
                        'latest_report_date' => optional($latestReport?->report_date)->format('Y-m-d'),
                    ];
                })
                ->values(),
        ]);
    }
}

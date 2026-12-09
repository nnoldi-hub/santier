<?php

namespace App\Support;

use App\Mail\BudgetAlertMail;
use App\Models\BudgetAlertState;
use App\Models\Project;
use App\Models\ProjectPhase;
use App\Models\User;
use App\Notifications\OperationalReminderNotification;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Mail;

/**
 * Budget alerts for the Cost Control Center:
 *
 * - check(): when a project or a phase moves to "at risk" or "over budget"
 *   (worse than the status seen at the previous check), the account admins
 *   get an in-app notification and one email listing what changed;
 * - weeklyDigest(): every Monday, the projects that need attention.
 *
 * "Costuri lipsa?" never triggers an alert on its own (it usually means
 * invoices not entered yet); it shows up in the weekly digest.
 */
class BudgetAlerts
{
    private const RANK = [
        ProjectCostCalculator::HEALTH_AT_RISK => 1,
        ProjectCostCalculator::HEALTH_OVER_BUDGET => 2,
    ];

    private const DIGEST_STATUSES = [
        ProjectCostCalculator::HEALTH_OVER_BUDGET,
        ProjectCostCalculator::HEALTH_AT_RISK,
        ProjectCostCalculator::HEALTH_MISSING_COSTS,
    ];

    private const CLOSED_PROJECT_STATUSES = ['completed', 'cancelled'];

    /**
     * Checks every open project of the account and sends the alerts.
     *
     * @return array<int, array<string, mixed>> the alerts sent
     */
    public static function check(int $tenantId, bool $send = true): array
    {
        return TenantContext::runAs($tenantId, function () use ($tenantId, $send) {
            $alerts = [];

            foreach (self::openProjects($tenantId) as $project) {
                $project = self::evaluate($project);

                $scopes = [['key' => 'project', 'phase' => null, 'health' => $project->ccc_health, 'budget' => $project->ccc_budget, 'actual' => $project->ccc_actual, 'progress' => $project->ccc_progress]];
                foreach ($project->ccc_phases as $phaseRow) {
                    $scopes[] = $phaseRow;
                }

                $states = BudgetAlertState::query()->where('project_id', $project->id)->get()->keyBy('scope_key');
                $seen = [];

                foreach ($scopes as $scope) {
                    $seen[] = $scope['key'];
                    $status = $scope['health']['status'];
                    $state = $states->get($scope['key']);
                    $previousRank = self::RANK[$state?->status] ?? 0;
                    $rank = self::RANK[$status] ?? 0;

                    $worse = $rank > 0 && $rank > $previousRank;

                    BudgetAlertState::query()->updateOrCreate(
                        ['project_id' => $project->id, 'scope_key' => $scope['key']],
                        [
                            'tenant_id' => $tenantId,
                            'phase_id' => $scope['phase']?->id,
                            'status' => $status,
                            'alerted_at' => $worse ? now() : $state?->alerted_at,
                        ]
                    );

                    if ($worse) {
                        $alerts[] = self::alertRow($project, $scope);
                    }
                }

                // Phases that no longer exist.
                BudgetAlertState::query()->where('project_id', $project->id)->whereNotIn('scope_key', $seen)->delete();
            }

            if ($send && $alerts !== []) {
                self::send($tenantId, $alerts, 'alert');
            }

            return $alerts;
        });
    }

    /**
     * The Monday summary: open projects over budget, at risk or with costs
     * that look missing.
     *
     * @return array<int, array<string, mixed>>
     */
    public static function weeklyDigest(int $tenantId, bool $send = true): array
    {
        return TenantContext::runAs($tenantId, function () use ($tenantId, $send) {
            $rows = [];

            foreach (self::openProjects($tenantId) as $project) {
                $project = self::evaluate($project);
                if (! in_array($project->ccc_health['status'], self::DIGEST_STATUSES, true)) {
                    continue;
                }

                $row = self::alertRow($project, [
                    'key' => 'project', 'phase' => null, 'health' => $project->ccc_health,
                    'budget' => $project->ccc_budget, 'actual' => $project->ccc_actual, 'progress' => $project->ccc_progress,
                ]);
                $row['phases_over'] = collect($project->ccc_phases)
                    ->filter(fn (array $phase) => $phase['health']['status'] === ProjectCostCalculator::HEALTH_OVER_BUDGET)
                    ->map(fn (array $phase) => $phase['phase']->name . ' (' . self::money($phase['actual'] - $phase['budget']) . ' peste)')
                    ->values()
                    ->all();
                $rows[] = $row;
            }

            usort($rows, fn ($left, $right) => array_search($left['status'], self::DIGEST_STATUSES, true) <=> array_search($right['status'], self::DIGEST_STATUSES, true));

            if ($send && $rows !== []) {
                self::send($tenantId, $rows, 'digest');
            }

            return $rows;
        });
    }

    /**
     * Account admins: they decide on budgets.
     *
     * @return Collection<int, User>
     */
    public static function recipients(int $tenantId): Collection
    {
        return User::query()
            ->where(function ($query) use ($tenantId) {
                $query->where('tenant_id', $tenantId)
                    ->orWhere('current_tenant_id', $tenantId)
                    ->orWhereHas('tenantMemberships', fn ($membership) => $membership->where('tenant_id', $tenantId));
            })
            ->get()
            ->filter(fn (User $user) => $user->hasRole('tenant_admin'))
            ->values();
    }

    private static function openProjects(int $tenantId): Collection
    {
        return Project::query()
            ->where('tenant_id', $tenantId)
            ->where(fn ($query) => $query->whereNull('status')->orWhereNotIn('status', self::CLOSED_PROJECT_STATUSES))
            ->with('phases:id,project_id,name,progress_pct,order')
            ->orderBy('id')
            ->get();
    }

    /**
     * Same figures as the Cost Control Center page.
     */
    private static function evaluate(Project $project): Project
    {
        $budget = ProjectCostCalculator::projectBudget($project)['amount'];
        $actual = ProjectCostCalculator::actualCosts($project)['total'];
        $progress = ProjectCostCalculator::progressPct($project);

        $project->ccc_budget = $budget;
        $project->ccc_actual = $actual;
        $project->ccc_progress = $progress;
        $project->ccc_health = ProjectCostCalculator::budgetHealth($budget, $actual, $progress, ProjectCostCalculator::phasesForecast($project, $actual));
        $project->ccc_phases = $project->phases->map(function (ProjectPhase $phase) use ($project) {
            $phaseBudget = ProjectCostCalculator::phaseBudget($project, $phase);
            $amount = $phaseBudget['source'] === ProjectCostCalculator::BUDGET_SOURCE_NONE ? null : $phaseBudget['amount'];
            $phaseActual = ProjectCostCalculator::actualCosts($project, (int) $phase->id)['total'];

            return [
                'key' => 'phase:' . $phase->id,
                'phase' => $phase,
                'budget' => $amount,
                'actual' => $phaseActual,
                'progress' => (int) $phase->progress_pct,
                'health' => ProjectCostCalculator::budgetHealth($amount, $phaseActual, (int) $phase->progress_pct),
            ];
        })->all();

        return $project;
    }

    private static function alertRow(Project $project, array $scope): array
    {
        return [
            'project_id' => $project->id,
            'project_name' => $project->name,
            'phase_name' => $scope['phase']?->name,
            'status' => $scope['health']['status'],
            'status_label' => $scope['health']['status_label'],
            'budget' => $scope['budget'],
            'actual' => $scope['actual'],
            'consumed_pct' => $scope['health']['consumed_pct'],
            'progress_pct' => $scope['progress'],
            'forecast' => $scope['health']['forecast'],
            'forecast_label' => $scope['health']['forecast_label'],
            'url' => route('cost-tracking.show', $project->id),
        ];
    }

    private static function send(int $tenantId, array $rows, string $type): void
    {
        $recipients = self::recipients($tenantId);
        $whiteLabel = (bool) (DocumentBranding::resolve($tenantId)['white_label'] ?? false);

        foreach ($recipients as $recipient) {
            if ($type === 'alert') {
                foreach ($rows as $row) {
                    $recipient->notify(new OperationalReminderNotification(
                        event: 'budget_alert',
                        title: $row['status'] === ProjectCostCalculator::HEALTH_OVER_BUDGET ? 'Peste buget' : 'Risc de depasire a bugetului',
                        message: self::sentence($row),
                        entityType: 'project',
                        entityId: (int) $row['project_id'],
                        projectId: (int) $row['project_id'],
                        projectName: $row['project_name'],
                        url: $row['url'],
                        severity: $row['status'] === ProjectCostCalculator::HEALTH_OVER_BUDGET ? 'high' : 'medium',
                    ));
                }
            } else {
                $recipient->notify(new OperationalReminderNotification(
                    event: 'budget_weekly_digest',
                    title: 'Rezumat saptamanal costuri',
                    message: count($rows) . ' ' . (count($rows) === 1 ? 'proiect cere' : 'proiecte cer') . ' atentie: ' . implode(', ', array_slice(array_column($rows, 'project_name'), 0, 3)) . (count($rows) > 3 ? '...' : ''),
                    entityType: 'project',
                    entityId: (int) $rows[0]['project_id'],
                    projectId: null,
                    projectName: null,
                    url: route('cost-tracking.index'),
                    severity: 'medium',
                ));
            }

            // The public demo accounts get the in-app notification only.
            if (! $recipient->email || DemoScope::isDemoUser($recipient)) {
                continue;
            }

            try {
                Mail::to($recipient->email)->send(new BudgetAlertMail($type, $rows, (string) $recipient->name, $whiteLabel));
            } catch (\Throwable $exception) {
                report($exception);
            }
        }
    }

    public static function sentence(array $row): string
    {
        $where = $row['project_name'] . ($row['phase_name'] ? ' / ' . $row['phase_name'] : '');

        if ($row['status'] === ProjectCostCalculator::HEALTH_OVER_BUDGET) {
            return $where . ': cost real ' . self::money($row['actual']) . ' peste bugetul de ' . self::money($row['budget']) . '.';
        }

        if ($row['status'] === ProjectCostCalculator::HEALTH_MISSING_COSTS) {
            return $where . ': progres ' . $row['progress_pct'] . '%, dar doar ' . self::pct($row['consumed_pct']) . ' din buget inregistrat. Lipsesc facturi?';
        }

        $sentence = $where . ': ' . self::pct($row['consumed_pct']) . ' din buget consumat la un progres de ' . $row['progress_pct'] . '%.';
        if (($row['forecast'] ?? null) !== null) {
            $sentence .= ' Estimat la final: ' . self::money($row['forecast']) . ' (' . $row['forecast_label'] . '), fata de bugetul de ' . self::money($row['budget']) . '.';
        }

        return $sentence;
    }

    public static function money(?float $value): string
    {
        return $value === null ? '-' : number_format($value, 0, ',', '.') . ' RON';
    }

    private static function pct(?float $value): string
    {
        return $value === null ? '-' : rtrim(rtrim(number_format($value, 1, ',', '.'), '0'), ',') . '%';
    }
}

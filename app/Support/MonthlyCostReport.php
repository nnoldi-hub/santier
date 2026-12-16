<?php

namespace App\Support;

use App\Mail\MonthlyCostReportMail;
use App\Models\CostEntry;
use App\Models\EFacturaInboxMessage;
use App\Models\Project;
use App\Models\Quote;
use App\Notifications\OperationalReminderNotification;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Mail;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;

/**
 * The report a director gets on the 1st of the month: for every open site,
 * what was spent last month, where the budget stands, the estimated final
 * cost and margin, and what is left to put in order (costs without a phase,
 * SPV invoices not yet put on a site). The accountant export of the month
 * is attached.
 */
class MonthlyCostReport
{
    /**
     * @return array{month: string, projects: array<int, array<string, mixed>>, totals: array<string, float>, unassigned_invoices: int}
     */
    public static function build(int $tenantId, Carbon $month): array
    {
        return TenantContext::runAs($tenantId, function () use ($tenantId, $month) {
            $from = $month->copy()->startOfMonth();
            $to = $month->copy()->endOfMonth();

            $projects = Project::query()
                ->where('tenant_id', $tenantId)
                ->where(fn ($query) => $query->whereNull('status')->orWhereNotIn('status', ['completed', 'cancelled']))
                ->orderBy('name')
                ->get();

            $euro = EuroCost::forProjects($projects);

            $rows = [];
            foreach ($projects as $project) {
                $entries = CostEntry::query()->where('tenant_id', $tenantId)->where('project_id', $project->id);
                $monthCost = (float) (clone $entries)->whereBetween('incurred_on', [$from->toDateString(), $to->toDateString()])->sum('amount_net');
                $unassigned = (clone $entries)->whereNull('phase_id');
                $unassignedSum = (float) (clone $unassigned)->sum('amount_net');
                $unassignedCount = (clone $unassigned)->count();

                $health = ProjectCostCalculator::projectHealth($project);
                if ($health['actual']['total'] == 0.0 && $health['budget'] === null) {
                    continue;
                }

                $sold = Quote::query()->where('tenant_id', $tenantId)->where('project_id', $project->id)->where('status', 'accepted')->sum('total_net');
                $sold = $sold > 0 ? round((float) $sold, 2) : null;
                $forecast = $health['health']['forecast'];

                $rows[] = [
                    'project_id' => $project->id,
                    'name' => $project->name,
                    'month_cost' => round($monthCost, 2),
                    'actual' => round($health['actual']['total'], 2),
                    'actual_eur' => $euro[$project->id]['eur'],
                    'per_sqm_eur' => $euro[$project->id]['per_sqm_eur'],
                    'budget' => $health['budget'],
                    'consumed_pct' => $health['health']['consumed_pct'],
                    'progress_pct' => $health['progress'],
                    'forecast' => $forecast,
                    'forecast_vs_budget' => $health['health']['forecast_vs_budget'],
                    'sold' => $sold,
                    'margin' => $sold !== null ? round($sold - ($forecast ?? $health['actual']['total']), 2) : null,
                    'margin_is_forecast' => $forecast !== null,
                    'status' => $health['health']['status'],
                    'status_label' => $health['health']['status_label'],
                    'unassigned_sum' => round($unassignedSum, 2),
                    'unassigned_count' => $unassignedCount,
                    'url' => route('cost-tracking.show', $project->id),
                ];
            }

            // The sites that need attention first.
            $order = [ProjectCostCalculator::HEALTH_OVER_BUDGET, ProjectCostCalculator::HEALTH_AT_RISK, ProjectCostCalculator::HEALTH_MISSING_COSTS];
            usort($rows, function ($left, $right) use ($order) {
                $rank = fn ($row) => ($index = array_search($row['status'], $order, true)) === false ? 9 : $index;

                return [$rank($left), -$left['month_cost']] <=> [$rank($right), -$right['month_cost']];
            });

            return [
                'month' => $from->format('Y-m'),
                'month_label' => self::monthLabel($from),
                'projects' => $rows,
                'totals' => [
                    'month_cost' => round(array_sum(array_column($rows, 'month_cost')), 2),
                    'actual' => round(array_sum(array_column($rows, 'actual')), 2),
                ],
                'unassigned_invoices' => EFacturaInboxMessage::query()->where('tenant_id', $tenantId)->where('status', EFacturaInboxMessage::STATUS_NEW)->count(),
            ];
        });
    }

    /**
     * Sends the report to the account admins. Nothing is sent when no site
     * has costs or a budget.
     */
    public static function send(int $tenantId, Carbon $month): ?array
    {
        $report = self::build($tenantId, $month);
        if ($report['projects'] === []) {
            return null;
        }

        $from = $month->copy()->startOfMonth();
        $hasDocuments = TenantContext::runAs($tenantId, fn () => AccountantExport::rows($tenantId, $from, $from->copy()->endOfMonth())->isNotEmpty());
        $report['has_documents'] = $hasDocuments;

        // No cost documents in the month: an empty spreadsheet helps nobody.
        $attachment = ! $hasDocuments ? null : TenantContext::runAs($tenantId, function () use ($tenantId, $from) {
            $path = tempnam(sys_get_temp_dir(), 'mcr');
            (new Xlsx(AccountantExport::spreadsheet($tenantId, $from, $from->copy()->endOfMonth())))->save($path);
            $content = (string) file_get_contents($path);
            @unlink($path);

            return $content;
        });

        $whiteLabel = (bool) (DocumentBranding::resolve($tenantId)['white_label'] ?? false);

        foreach (BudgetAlerts::recipients($tenantId) as $recipient) {
            $recipient->notify(new OperationalReminderNotification(
                event: 'monthly_cost_report',
                title: 'Raport lunar costuri: ' . $report['month_label'],
                message: count($report['projects']) . ' santiere, ' . BudgetAlerts::money($report['totals']['month_cost']) . ' cheltuiti in ' . $report['month_label'] . '.',
                entityType: 'project',
                entityId: (int) $report['projects'][0]['project_id'],
                projectId: null,
                projectName: null,
                url: route('cost-tracking.index'),
                severity: 'low',
            ));

            if (! $recipient->email || DemoScope::isDemoUser($recipient)) {
                continue;
            }

            try {
                Mail::to($recipient->email)->send(new MonthlyCostReportMail($report, (string) $recipient->name, $whiteLabel, $attachment));
            } catch (\Throwable $exception) {
                report($exception);
            }
        }

        return $report;
    }

    public static function monthLabel(Carbon $month): string
    {
        $names = [1 => 'ianuarie', 'februarie', 'martie', 'aprilie', 'mai', 'iunie', 'iulie', 'august', 'septembrie', 'octombrie', 'noiembrie', 'decembrie'];

        return $names[(int) $month->format('n')] . ' ' . $month->format('Y');
    }
}

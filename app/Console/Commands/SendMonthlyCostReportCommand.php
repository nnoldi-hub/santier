<?php

namespace App\Console\Commands;

use App\Models\Tenant;
use App\Support\MonthlyCostReport;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;

class SendMonthlyCostReportCommand extends Command
{
    protected $signature = 'reports:monthly-costs {--tenant= : Only this account} {--luna= : Month as YYYY-MM (default: last month)}';

    protected $description = 'Trimite raportul lunar de costuri pe santiere administratorilor fiecarui cont';

    public function handle(): int
    {
        $month = $this->option('luna')
            ? Carbon::createFromFormat('Y-m-d', $this->option('luna') . '-01')
            : now('Europe/Bucharest')->subMonthNoOverflow()->startOfMonth();

        $tenants = Tenant::query()
            ->when($this->option('tenant'), fn ($query, $tenant) => $query->whereKey((int) $tenant))
            ->orderBy('id')
            ->pluck('id');

        foreach ($tenants as $tenantId) {
            try {
                $report = MonthlyCostReport::send((int) $tenantId, $month);
                if ($report) {
                    $this->line('Cont ' . $tenantId . ': raport ' . $report['month'] . ' cu ' . count($report['projects']) . ' santiere');
                }
            } catch (\Throwable $exception) {
                report($exception);
                $this->error('Cont ' . $tenantId . ': ' . $exception->getMessage());
            }
        }

        return self::SUCCESS;
    }
}

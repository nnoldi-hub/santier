<?php

namespace App\Console\Commands;

use App\Models\Tenant;
use App\Support\BudgetAlerts;
use Illuminate\Console\Command;

class CheckBudgetAlertsCommand extends Command
{
    protected $signature = 'budgets:check-alerts {--tenant= : Only this account} {--digest : Send the weekly summary instead}';

    protected $description = 'Trimite alertele de buget (proiecte si etape peste buget sau in risc) sau rezumatul saptamanal';

    public function handle(): int
    {
        $tenants = Tenant::query()
            ->when($this->option('tenant'), fn ($query, $tenant) => $query->whereKey((int) $tenant))
            ->orderBy('id')
            ->pluck('id');

        foreach ($tenants as $tenantId) {
            try {
                $rows = $this->option('digest')
                    ? BudgetAlerts::weeklyDigest((int) $tenantId)
                    : BudgetAlerts::check((int) $tenantId);

                if ($rows !== []) {
                    $this->line('Cont ' . $tenantId . ': ' . count($rows) . ($this->option('digest') ? ' proiecte in rezumat' : ' alerte noi'));
                }
            } catch (\Throwable $exception) {
                report($exception);
                $this->error('Cont ' . $tenantId . ': ' . $exception->getMessage());
            }
        }

        return self::SUCCESS;
    }
}

<?php

namespace App\Console\Commands;

use App\Support\CostLedger;
use Illuminate\Console\Command;

/**
 * Rebuilds the cost ledger from material invoices, cost documents and
 * timesheets. Run once after installing the ledger, and nightly as a safety
 * net for changes made outside the app's models (imports, manual SQL).
 */
class RebuildCostLedgerCommand extends Command
{
    protected $signature = 'costs:rebuild-ledger {--tenant= : Only this tenant id}';

    protected $description = 'Reconstruieste registrul de costuri din facturi, documente si pontaj';

    public function handle(): int
    {
        $tenantId = $this->option('tenant') !== null ? (int) $this->option('tenant') : null;

        $result = activity()->withoutLogs(fn () => CostLedger::rebuild($tenantId));

        $this->info("Inregistrari verificate: {$result['written']}. Linii orfane sterse: {$result['removed']}.");

        return self::SUCCESS;
    }
}

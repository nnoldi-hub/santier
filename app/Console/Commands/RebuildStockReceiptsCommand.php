<?php

namespace App\Console\Commands;

use App\Support\SiteStock;
use Illuminate\Console\Command;

class RebuildStockReceiptsCommand extends Command
{
    protected $signature = 'stock:rebuild-receipts {--tenant= : Only this account}';

    protected $description = 'Reface intrarile pe stocul santierelor din liniile facturilor de materiale';

    public function handle(): int
    {
        $result = SiteStock::rebuildReceipts($this->option('tenant') ? (int) $this->option('tenant') : null);
        $this->info("Intrari verificate: {$result['written']}. Intrari fara factura sterse: {$result['removed']}.");

        return self::SUCCESS;
    }
}

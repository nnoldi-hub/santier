<?php

namespace App\Console\Commands;

use App\Models\CostEntry;
use App\Models\Scopes\TenantScope;
use App\Support\BnrRates;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Throwable;

/**
 * Today's BNR rates; on the first run (or with --year) also the past years
 * of the costs already recorded, from the BNR yearly archive.
 */
class SyncBnrRatesCommand extends Command
{
    protected $signature = 'rates:bnr {--year=* : Ani de descarcat din arhiva BNR (ex. --year=2026)}';

    protected $description = 'Descarca cursurile BNR (EUR, USD) pentru costurile in euro';

    public function handle(): int
    {
        $years = array_map('intval', (array) $this->option('year'));
        if ($years === []) {
            $first = CostEntry::withoutGlobalScope(TenantScope::class)->min('incurred_on');
            $years = BnrRates::missingYears($first ? Carbon::parse($first) : null);
        }

        $failed = false;
        foreach ($years as $year) {
            try {
                $this->info('Anul ' . $year . ': ' . BnrRates::syncYear($year) . ' cursuri.');
            } catch (Throwable $exception) {
                $failed = true;
                $this->error('Anul ' . $year . ': ' . $exception->getMessage());
            }
        }

        try {
            $this->info('Azi: ' . BnrRates::syncLatest() . ' cursuri.');
        } catch (Throwable $exception) {
            $failed = true;
            $this->error('Azi: ' . $exception->getMessage());
        }

        return $failed ? self::FAILURE : self::SUCCESS;
    }
}

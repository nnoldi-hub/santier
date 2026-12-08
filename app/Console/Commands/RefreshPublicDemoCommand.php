<?php

namespace App\Console\Commands;

use Database\Seeders\PublicDemoSeeder;
use Illuminate\Console\Command;

class RefreshPublicDemoCommand extends Command
{
    protected $signature = 'demo:refresh';

    protected $description = 'Refresh public demo account and demo dataset';

    public function handle(): int
    {
        // Re-seeding the demo would otherwise fill the change history with
        // hundreds of "Creat" rows every night.
        activity()->withoutLogs(fn () => $this->call('db:seed', [
            '--class' => PublicDemoSeeder::class,
            '--force' => true,
        ]));

        // The seeder saves quotes before their lines, so accepted demo quotes
        // would otherwise have no budget per phase.
        activity()->withoutLogs(fn () => $this->call('budgets:generate-missing'));

        $this->info('Public demo account and dataset refreshed.');

        return self::SUCCESS;
    }
}

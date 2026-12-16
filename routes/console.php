<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// Schedule::command() spawns each due job as a separate OS process (needs
// proc_open), which is disabled on this shared host - every entry below runs
// via Schedule::call()+Artisan::call() instead, in-process, no proc_open.
Schedule::call(fn () => Artisan::call('exports:run-scheduled'))->everyMinute();
Schedule::call(fn () => Artisan::call('emails:send-trial-lifecycle'))->dailyAt('09:00');
Schedule::call(fn () => Artisan::call('demo:refresh'))->dailyAt('03:00');
Schedule::call(fn () => Artisan::call('notifications:send-operational-reminders'))->dailyAt('08:00');
Schedule::call(fn () => Artisan::call('briefing:send-daily'))->everyFiveMinutes();
Schedule::call(fn () => Artisan::call('emails:poll-prospect-inbox'))->everyFiveMinutes();
Schedule::call(fn () => Artisan::call('backup:run'))->dailyAt('02:30');
Schedule::call(fn () => Artisan::call('stock:rebuild-receipts'))->dailyAt('02:40');
Schedule::call(fn () => Artisan::call('costs:rebuild-ledger'))->dailyAt('02:45');
Schedule::call(fn () => Artisan::call('efactura:sync-inbox'))->hourlyAt(15);
Schedule::call(fn () => Artisan::call('budgets:check-alerts'))->hourlyAt(50);
Schedule::call(fn () => Artisan::call('budgets:check-alerts', ['--digest' => true]))->timezone('Europe/Bucharest')->weeklyOn(1, '07:30');
// BNR publishes around 13:00; the archive is filled in on the first run.
Schedule::call(fn () => Artisan::call('rates:bnr'))->timezone('Europe/Bucharest')->weekdays()->at('13:35');
Schedule::call(fn () => Artisan::call('rates:bnr'))->timezone('Europe/Bucharest')->dailyAt('07:35');
Schedule::call(fn () => Artisan::call('reports:monthly-costs'))->timezone('Europe/Bucharest')->monthlyOn(1, '08:00');

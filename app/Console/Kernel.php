<?php

namespace App\Console;

use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Console\Kernel as ConsoleKernel;

class Kernel extends ConsoleKernel
{
    /**
     * Define the application's command schedule.
     */
    protected function schedule(Schedule $schedule): void
    {
         $schedule->command('app:send-activity-reminders')->dailyAt('06:00');
         $schedule->command('market-prices:sync')->everySixHours()->withoutOverlapping();
         $schedule->command('cooperatives:sync-tfc')->monthly()->withoutOverlapping();
         $schedule->command('prices:sync-kcp')
            ->cron('30 8 * * 5,6')
            ->timezone('Africa/Dar_es_Salaam')
            ->withoutOverlapping();
         $schedule->call(function () {
            app(\App\Services\MarketPriceSyncService::class)->sync();
        })->dailyAt('06:00');
    }

    /**
     * Register the commands for the application.
     */
    protected function commands(): void
    {
        $this->load(__DIR__.'/Commands');

        require base_path('routes/console.php');
    }
}

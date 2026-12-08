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
        $schedule->command('send-push:cron')->everyMinute();
        $schedule->command('notification-clear:cron')->daily();
        $schedule->command('subscriptions:check-expirations')->hourly();
        $schedule->command('eventfrog:sync')
            ->dailyAt('02:00')
            ->timezone('Europe/Zurich')
            ->withoutOverlapping();
        $schedule->command('eventfrog:sync --full')
            ->monthlyOn(1, '03:00')
            ->timezone('Europe/Zurich')
            ->withoutOverlapping();
    }

    /**
     * Register the commands for the application.
     */
    protected function commands(): void
    {
        $this->load(__DIR__ . '/Commands');

        require base_path('routes/console.php');
    }
}

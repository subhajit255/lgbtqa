<?php

namespace App\Console\Commands;

use App\Models\UserSubscription;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

class CheckSubscriptionExpirations extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'subscriptions:check-expirations';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Check for expired subscriptions and update status to EXPIRED';

    /**
     * Execute the console command.
     */
    public function handle()
    {
        $this->info('Checking for expired subscriptions...');

        // 1. Expire any ACTIVE subscriptions that have passed expires_at
        $expiredCount = UserSubscription::where('status', 'ACTIVE')
            ->whereNotNull('expires_at')
            ->where('expires_at', '<', now())
            ->update([
                'status' => 'EXPIRED',
            ]);

        // 2. Expire any GRACE_PERIOD subscriptions that have exceeded the 16-day grace period window
        $graceExpiredCount = UserSubscription::where('status', 'GRACE_PERIOD')
            ->whereNotNull('expires_at')
            ->where('expires_at', '<', now()->subDays(16))
            ->update([
                'status' => 'EXPIRED',
            ]);

        $totalExpired = $expiredCount + $graceExpiredCount;

        if ($totalExpired > 0) {
            Log::info("[SUBSCRIPTIONS] CheckSubscriptionExpirations: Marked {$totalExpired} subscriptions as EXPIRED.", [
                'active_expired' => $expiredCount,
                'grace_expired'  => $graceExpiredCount,
            ]);
        }

        $this->info("Completed. Marked {$totalExpired} subscriptions as EXPIRED ({$expiredCount} active, {$graceExpiredCount} grace period).");

        return Command::SUCCESS;
    }
}

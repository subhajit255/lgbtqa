<?php

namespace App\Console\Commands;

use App\Services\EventfrogService;
use Illuminate\Console\Command;

class SyncEventfrogEvents extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'eventfrog:sync
                            {--full : Perform a full refresh of upcoming events instead of a delta update}
                            {--country= : ISO 3166-1 alpha-2 country code (default from config, e.g. CH)}
                            {--days=3 : Overlap window in days for modifiedSince delta updates}
                            {--from= : Optional ISO 8601 start date filter}
                            {--max-pages= : Optional maximum number of pages to fetch}';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Sync events, rubrics, locations, and images from Eventfrog Public API v1';

    /**
     * Execute the console command.
     */
    public function handle(EventfrogService $eventfrog)
    {
        logger("event start sync");
        // $options = [
        //     'full' => (bool) $this->option('full'),
        //     'country' => $this->option('country') ?: config('services.eventfrog.country', 'CH'),
        //     'days' => (int) ($this->option('days') ?: 3),
        //     'from' => $this->option('from'),
        //     'max_pages' => $this->option('max-pages'),
        // ];

        // $mode = $options['full'] ? 'full' : "delta ({$options['days']}d)";
        // $this->info("Starting Eventfrog sync [{$mode}] for country={$options['country']}...");

        // try {
        //     $stats = $eventfrog->syncEvents($options);

        //     $this->info(sprintf(
        //         'Eventfrog sync complete: pages=%d, fetched=%d, created=%d, updated=%d, skipped=%d',
        //         $stats['pages'],
        //         $stats['fetched'],
        //         $stats['created'],
        //         $stats['updated'],
        //         $stats['skipped']
        //     ));

        //     return self::SUCCESS;
        // } catch (\Throwable $e) {
        //     $this->error('Eventfrog sync failed: ' . $e->getMessage());
        //     return self::FAILURE;
        // }
    }
}

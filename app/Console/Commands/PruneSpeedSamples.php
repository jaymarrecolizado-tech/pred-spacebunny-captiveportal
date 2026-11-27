<?php

namespace App\Console\Commands;

use App\Models\SpeedClientSample;
use App\Models\SpeedSiteSample;
use Illuminate\Console\Command;

/**
 * Keeps the speed database from growing without limit.
 *
 * Site samples are kept for 30 days so the trend page has history. Client
 * counter snapshots are only needed to calculate the next sample, so they
 * are kept for two days.
 */
class PruneSpeedSamples extends Command
{
    protected $signature = 'omada:prune-samples
        {--days=30 : Days of site samples to keep}
        {--client-days=2 : Days of client counter snapshots to keep}';

    protected $description = 'Delete speed samples older than the retention window';

    public function handle(): int
    {
        $siteDays = max(1, (int) $this->option('days'));
        $clientDays = max(1, (int) $this->option('client-days'));

        $sites = SpeedSiteSample::where('captured_at', '<', now()->subDays($siteDays))->delete();
        $clients = SpeedClientSample::where('captured_at', '<', now()->subDays($clientDays))->delete();

        $this->info("Deleted {$sites} site samples older than {$siteDays} days and {$clients} client samples older than {$clientDays} days.");

        return self::SUCCESS;
    }
}

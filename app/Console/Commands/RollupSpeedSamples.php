<?php

namespace App\Console\Commands;

use App\Models\SpeedDailySummary;
use App\Models\SpeedSiteSample;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;

/**
 * Builds one daily traffic summary from the raw site samples.
 *
 * Idempotent: a day is recomputed from its samples and upserted, so running
 * it again (or missing a night) simply rewrites the same numbers. The
 * nightly job rebuilds the last three days, which heals a missed run while
 * the raw samples are still inside the 30-day retention window.
 */
class RollupSpeedSamples extends Command
{
    protected $signature = 'omada:speed-rollup
        {--days=3 : Rebuild summaries for the last N days, including today}
        {--backfill : Rebuild a summary for every day that has raw samples}';

    protected $description = 'Build daily traffic summaries from the raw speed samples';

    public function handle(): int
    {
        $days = $this->daysToRollup();
        $written = 0;

        foreach ($days as $day) {
            if ($this->rollupDay($day) !== null) {
                $written++;
            }
        }

        Cache::forget('speed.trend.14d');

        $this->info("Wrote {$written} daily speed summaries.");

        return self::SUCCESS;
    }

    /** @return Collection<int, Carbon> */
    private function daysToRollup(): Collection
    {
        if ($this->option('backfill')) {
            return SpeedSiteSample::query()
                ->whereNotNull('down_mbps')
                ->selectRaw('DATE(captured_at) as day')
                ->groupByRaw('DATE(captured_at)')
                ->orderByRaw('DATE(captured_at)')
                ->pluck('day')
                ->map(fn (string $day): Carbon => Carbon::parse($day)->startOfDay());
        }

        $count = max(1, (int) $this->option('days'));
        $days = collect();

        for ($i = $count - 1; $i >= 0; $i--) {
            $days->push(now()->subDays($i)->startOfDay());
        }

        return $days;
    }

    private function rollupDay(Carbon $day): ?SpeedDailySummary
    {
        $row = SpeedSiteSample::query()
            ->whereBetween('captured_at', [$day->copy()->startOfDay(), $day->copy()->endOfDay()])
            ->whereNotNull('down_mbps')
            ->selectRaw('COUNT(*) as samples_count,
                COUNT(DISTINCT site_id) as sampled_sites,
                COALESCE(SUM(delta_down_bytes), 0) as down_bytes,
                COALESCE(SUM(delta_up_bytes), 0) as up_bytes,
                COALESCE(SUM(matched_clients), 0) as matched_clients,
                COALESCE(SUM(unmatched_clients), 0) as unmatched_clients,
                AVG(down_mbps) as avg_down_mbps,
                AVG(up_mbps) as avg_up_mbps,
                MAX(down_mbps) as peak_down_mbps')
            ->first();

        if ($row === null || (int) $row->samples_count === 0) {
            SpeedDailySummary::whereDate('sampled_on', $day->toDateString())->delete();

            return null;
        }

        return SpeedDailySummary::updateOrCreate(
            ['sampled_on' => $day->toDateString()],
            [
                'samples_count' => (int) $row->samples_count,
                'sampled_sites' => (int) $row->sampled_sites,
                'down_bytes' => (int) $row->down_bytes,
                'up_bytes' => (int) $row->up_bytes,
                'matched_clients' => (int) $row->matched_clients,
                'unmatched_clients' => (int) $row->unmatched_clients,
                'avg_down_mbps' => $row->avg_down_mbps === null ? null : (float) $row->avg_down_mbps,
                'avg_up_mbps' => $row->avg_up_mbps === null ? null : (float) $row->avg_up_mbps,
                'peak_down_mbps' => $row->peak_down_mbps === null ? null : (float) $row->peak_down_mbps,
            ],
        );
    }
}

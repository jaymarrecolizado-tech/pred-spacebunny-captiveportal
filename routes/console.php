<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// Actual traffic samples. The command checks the controller itself, so a missing
// or broken Omada connection is recorded as an empty run rather than a crash.
Schedule::command('omada:speed-sample')
    ->everyFiveMinutes()
    ->withoutOverlapping()
    ->onOneServer();

// A local compressed dump with a 14-day retention window. It is not off-server
// storage; add an external destination once one is approved.
Schedule::command('db:backup')
    ->dailyAt('02:30')
    ->withoutOverlapping()
    ->onOneServer();

// The sample tables grow by roughly 55k rows a day. Keep 30 days of site
// history for the trend chart and two days of client counters for deltas.
Schedule::command('omada:prune-samples')
    ->dailyAt('03:00')
    ->withoutOverlapping()
    ->onOneServer();

// Daily totals survive the 30-day prune, so the trend keeps its history.
// Runs before the prune and rebuilds the last three days, healing a missed
// night while the raw samples are still around.
Schedule::command('omada:speed-rollup')
    ->dailyAt('00:10')
    ->withoutOverlapping()
    ->onOneServer();

// In-app operational alerts for admins: stale samples, stale backups, and
// critical sites. Deduplicated to at most one per alert per day.
Schedule::command('omada:alert-check')
    ->hourly()
    ->withoutOverlapping()
    ->onOneServer();

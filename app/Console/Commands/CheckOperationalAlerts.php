<?php

namespace App\Console\Commands;

use App\Enums\UserRole;
use App\Models\SpeedSiteSample;
use App\Models\User;
use App\Services\Sites\SiteHealth;
use Filament\Notifications\Notification;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\File;

/**
 * Hourly operational checks, reported as in-app notifications to admins.
 *
 * Each alert is deduplicated for 24 hours through the cache, so a continuing
 * problem produces one notification a day instead of one an hour. This only
 * covers problems visible inside the application; it is not a replacement
 * for external uptime monitoring of the server itself.
 */
class CheckOperationalAlerts extends Command
{
    protected $signature = 'omada:alert-check
        {--backup-path= : Directory holding db-*.sql.gz backups; defaults to storage/app/backups}';

    protected $description = 'Notify admins about stale samples, stale backups, and critical sites';

    public function handle(SiteHealth $health): int
    {
        $recipients = $this->recipients();

        if ($recipients->isEmpty()) {
            $this->info('No active admin users to notify.');

            return self::SUCCESS;
        }

        $sent = 0;
        $sent += $this->staleSamplesAlert($recipients) ? 1 : 0;
        $sent += $this->staleBackupAlert($recipients) ? 1 : 0;
        $sent += $this->criticalSitesAlert($recipients, $health) ? 1 : 0;

        $this->info("Sent {$sent} operational alert(s).");

        return self::SUCCESS;
    }

    /** @return Collection<int, User> */
    private function recipients(): Collection
    {
        return User::query()
            ->where('is_active', true)
            ->whereIn('role', [UserRole::SuperAdmin->value, UserRole::DictAdmin->value])
            ->get();
    }

    /** @param Collection<int, User> $recipients */
    private function staleSamplesAlert(Collection $recipients): bool
    {
        $latest = SpeedSiteSample::max('captured_at');

        if ($latest !== null && Carbon::parse($latest)->gt(now()->subHour())) {
            return false;
        }

        $body = $latest === null
            ? 'No speed samples have ever been stored. Check the Omada connection and scheduler.'
            : 'Last sample at '.$latest.'. Samples run every five minutes; check the server scheduler and Omada settings.';

        return $this->notifyOnce('samples-stale', $recipients, fn (): Notification => Notification::make()
            ->title('Speed sampling is stale')
            ->body($body)
            ->warning());
    }

    /** @param Collection<int, User> $recipients */
    private function staleBackupAlert(Collection $recipients): bool
    {
        $directory = (string) $this->option('backup-path') ?: storage_path('app/backups');
        $files = File::isDirectory($directory)
            ? array_filter(File::files($directory), fn ($file): bool => str_starts_with($file->getFilename(), 'db-') && str_ends_with($file->getFilename(), '.sql.gz'))
            : [];
        $latest = null;

        foreach ($files as $file) {
            $mtime = $file->getMTime();

            if ($mtime !== false && ($latest === null || $mtime > $latest)) {
                $latest = $mtime;
            }
        }

        if ($latest !== null && $latest > now()->subHours(36)->timestamp) {
            return false;
        }

        $body = $latest === null
            ? 'No database backup was found in storage/app/backups. Check the daily db:backup schedule.'
            : 'Newest backup is from '.date('Y-m-d H:i', $latest).'. Backups run daily at 02:30 server time.';

        return $this->notifyOnce('backup-stale', $recipients, fn (): Notification => Notification::make()
            ->title('Database backup is stale')
            ->body($body)
            ->danger());
    }

    /** @param Collection<int, User> $recipients */
    private function criticalSitesAlert(Collection $recipients, SiteHealth $health): bool
    {
        $reference = $recipients->first(fn (User $user): bool => $user->role === UserRole::SuperAdmin) ?? $recipients->first();

        if ($reference === null) {
            return false;
        }

        $critical = array_values(array_filter(
            $health->cards($reference),
            fn (array $card): bool => $card['health'] === 'critical',
        ));

        if ($critical === []) {
            return false;
        }

        $codes = array_slice(array_map(fn (array $card): string => $card['site']->site_code, $critical), 0, 5);
        $body = count($critical).' site(s) are critical. Worst first: '.implode(', ', $codes)
            .'. Open Action required for the full list and reasons.';

        return $this->notifyOnce('critical-sites', $recipients, fn (): Notification => Notification::make()
            ->title(count($critical).' site(s) need attention')
            ->body($body)
            ->danger());
    }

    /**
     * Send at most once per alert key per day. The cache is the dedupe store;
     * clearing it simply allows one duplicate, which is harmless.
     *
     * @param  Collection<int, User>  $recipients
     */
    private function notifyOnce(string $key, Collection $recipients, callable $make): bool
    {
        $cacheKey = 'alert.sent.'.$key;

        if (Cache::has($cacheKey)) {
            return false;
        }

        $make()->sendToDatabase($recipients);
        Cache::put($cacheKey, now()->toDateTimeString(), now()->addDay());

        return true;
    }
}

<?php

namespace Tests\Feature;

use App\Enums\ScopeType;
use App\Enums\UserRole;
use App\Models\Site;
use App\Models\SpeedSiteSample;
use App\Models\Supplier;
use App\Models\SurveyResponse;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\File;
use Tests\TestCase;

class OperationalAlertsTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private string $backupPath;

    protected function setUp(): void
    {
        parent::setUp();

        Cache::flush();

        $this->admin = User::factory()->create([
            'role' => UserRole::SuperAdmin,
            'scope_type' => ScopeType::All,
            'is_active' => true,
        ]);

        $this->backupPath = storage_path('app/test-backups');

        if (! File::isDirectory($this->backupPath)) {
            File::makeDirectory($this->backupPath, 0777, true);
        }

        foreach (File::glob($this->backupPath.'/*') ?: [] as $file) {
            File::delete($file);
        }
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->backupPath);

        parent::tearDown();
    }

    public function test_stale_samples_and_missing_backup_notify_only_admins_once(): void
    {
        $supplierUser = User::factory()->create([
            'role' => UserRole::SupplierAdmin,
            'scope_type' => ScopeType::Supplier,
            'is_active' => true,
        ]);

        $site = Site::factory()->create(['site_code' => 'ALERT-SITE']);
        $this->sample($site, now()->subHours(3));

        $this->runAlertCheck();
        $this->runAlertCheck();

        $this->assertSame(2, $this->admin->notifications()->count());
        $this->assertSame(0, $supplierUser->notifications()->count());
    }

    public function test_fresh_samples_and_a_fresh_backup_send_nothing(): void
    {
        $site = Site::factory()->create(['site_code' => 'FRESH-SITE']);
        $this->sample($site, now());

        File::put($this->backupPath.'/db-test.sql.gz', 'backup');

        $this->runAlertCheck();

        $this->assertSame(0, $this->admin->notifications()->count());
    }

    public function test_critical_sites_are_reported_once_a_day(): void
    {
        $supplier = Supplier::factory()->create();
        $site = Site::factory()->create([
            'supplier_id' => $supplier->id,
            'site_code' => 'CRITICAL-SITE',
        ]);

        for ($i = 0; $i < 20; $i++) {
            SurveyResponse::factory()->create([
                'site_id' => $site->id,
                'supplier_id' => $supplier->id,
                'overall_rating' => 2,
                'issue_category' => 'slow',
            ]);
        }

        $this->sample($site, now());
        File::put($this->backupPath.'/db-test.sql.gz', 'backup');

        $this->runAlertCheck();
        $this->runAlertCheck();

        $titles = $this->admin->notifications->pluck('data')->map(fn ($row) => data_get($row, 'title'))->all();

        $this->assertSame(['1 site(s) need attention'], $titles);
    }

    private function runAlertCheck(): void
    {
        $this->artisan('omada:alert-check', ['--backup-path' => $this->backupPath])->assertSuccessful();
    }

    private function sample(Site $site, Carbon $at): void
    {
        SpeedSiteSample::create([
            'site_id' => $site->id,
            'captured_at' => $at,
            'wireless_count' => 1,
        ]);
    }
}

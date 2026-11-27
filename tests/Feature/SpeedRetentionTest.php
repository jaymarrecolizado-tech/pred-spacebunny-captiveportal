<?php

namespace Tests\Feature;

use App\Enums\ScopeType;
use App\Enums\UserRole;
use App\Filament\Pages\SpeedMonitorPage;
use App\Models\Site;
use App\Models\SpeedClientSample;
use App\Models\SpeedSiteSample;
use App\Models\User;
use App\Services\Omada\OmadaSpeedMonitor;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Livewire\Livewire;
use Tests\TestCase;

class SpeedRetentionTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Filament::setCurrentPanel(Filament::getPanel('admin'));

        $this->actingAs(User::factory()->create([
            'role' => UserRole::SuperAdmin,
            'scope_type' => ScopeType::All,
        ]));
    }

    public function test_old_samples_are_pruned_but_recent_ones_are_kept(): void
    {
        $site = Site::factory()->create(['site_code' => 'RETENTION-SITE']);

        $old = $this->siteSample($site, now()->subDays(31));
        $new = $this->siteSample($site, now()->subDays(1));

        $oldClient = $this->clientSample($site, now()->subDays(5));
        $newClient = $this->clientSample($site, now()->subDays(1));

        $this->artisan('omada:prune-samples')->assertSuccessful();

        $this->assertNull(SpeedSiteSample::find($old->id));
        $this->assertNotNull(SpeedSiteSample::find($new->id));
        $this->assertNull(SpeedClientSample::find($oldClient->id));
        $this->assertNotNull(SpeedClientSample::find($newClient->id));
    }

    public function test_the_trend_only_counts_samples_inside_the_window(): void
    {
        Cache::forget('speed.trend.14d');

        $this->app->instance(OmadaSpeedMonitor::class, new class extends OmadaSpeedMonitor
        {
            public function snapshot(): array
            {
                return [];
            }
        });

        $site = Site::factory()->create(['site_code' => 'TREND-SITE']);

        $this->siteSample($site, now()->subDays(20), 999);
        $this->siteSample($site, now()->subDay(), 12.5);

        Livewire::test(SpeedMonitorPage::class)
            ->assertOk()
            ->assertSee('Measured traffic — last 14 days')
            ->assertSee('12.5')
            ->assertDontSee('999.0');
    }

    private function siteSample(Site $site, Carbon $at, float $mbps = 10): SpeedSiteSample
    {
        return SpeedSiteSample::create([
            'site_id' => $site->id,
            'captured_at' => $at,
            'down_mbps' => $mbps,
            'up_mbps' => 1,
            'delta_down_bytes' => 1_048_576,
            'delta_up_bytes' => 104_857,
            'sample_interval_seconds' => 300,
        ]);
    }

    private function clientSample(Site $site, Carbon $at): SpeedClientSample
    {
        return SpeedClientSample::create([
            'site_id' => $site->id,
            'captured_at' => $at,
            'mac_hash' => hash('sha256', $site->id.'-'.$at->timestamp),
            'traffic_down_bytes' => 1_000_000,
            'traffic_up_bytes' => 100_000,
        ]);
    }
}

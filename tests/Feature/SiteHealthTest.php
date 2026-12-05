<?php

namespace Tests\Feature;

use App\Enums\ScopeType;
use App\Enums\UserRole;
use App\Models\Site;
use App\Models\SpeedSiteSample;
use App\Models\Supplier;
use App\Models\SurveyResponse;
use App\Models\User;
use App\Services\Sites\SiteHealth;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/**
 * The triage rules, calibrated against the live distributions in Dec 2026:
 * a handful of survey answers must not outweigh silence, one failed
 * five-minute sample must not mark a site critical, and a site with radio
 * evidence but no survey answers must be triaged on the radio evidence.
 */
class SiteHealthTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private Supplier $supplier;

    protected function setUp(): void
    {
        parent::setUp();

        $this->user = User::factory()->create([
            'role' => UserRole::SuperAdmin,
            'scope_type' => ScopeType::All,
        ]);
        $this->supplier = Supplier::factory()->create();
    }

    public function test_a_small_extreme_sample_is_a_warning_not_critical(): void
    {
        $site = $this->site('SMALL-SAMPLE');
        $this->respond($site, 2, 1, 'slow');

        $card = $this->cardFor($site);

        $this->assertSame('warning', $card['health']);
    }

    public function test_a_sufficient_low_rating_is_critical(): void
    {
        $site = $this->site('LOW-RATING');
        $this->respond($site, 20, 2, 'slow');

        $card = $this->cardFor($site);

        $this->assertSame('critical', $card['health']);
        $this->assertNotEmpty($card['reasons']);
    }

    public function test_a_radio_only_site_is_triaged_on_radio_evidence(): void
    {
        $site = $this->site('RADIO-ONLY');
        $this->radioSamples($site, 24, apLow: 6, wireless: 10);

        $card = $this->cardFor($site);

        $this->assertSame('critical', $card['health']);
        $this->assertSame('ap7d', $card['low_rate_source']);
        $this->assertEqualsWithDelta(60.0, $card['low_rate_pct'], 0.1);
        $this->assertSame(40, $card['score']);
    }

    public function test_the_combined_count_is_the_fallback_before_directional_data_exists(): void
    {
        $site = $this->site('COMBINED-FALLBACK');
        $this->radioSamples($site, 24, apLow: null, combinedLow: 5, wireless: 10);

        $card = $this->cardFor($site);

        $this->assertSame('combined7d', $card['low_rate_source']);
        $this->assertEqualsWithDelta(50.0, $card['low_rate_pct'], 0.1);
        $this->assertSame('warning', $card['health']);
    }

    public function test_a_single_failed_sample_does_not_make_a_site_critical(): void
    {
        $site = $this->site('TRANSIENT-ERROR');
        $this->radioSamples($site, 23, apLow: 0, wireless: 10);
        $this->radioSamples($site, 1, apLow: 0, wireless: 0, error: 'Could not be read.', hoursAgo: 0);

        $card = $this->cardFor($site);

        $this->assertSame('good', $card['health']);
        $this->assertLessThan(50, $card['error_rate_7d']);
    }

    public function test_a_site_with_only_a_portal_sighting_has_no_evidence(): void
    {
        $site = $this->site('PORTAL-ONLY', ['portal_last_seen_at' => now()]);

        $card = $this->cardFor($site);

        $this->assertSame('nodata', $card['health']);
        $this->assertSame(0, $card['score']);
    }

    /** @param array<string, mixed> $overrides */
    private function site(string $code, array $overrides = []): Site
    {
        return Site::factory()->create([
            'supplier_id' => $this->supplier->id,
            'site_code' => $code,
            'name' => $code.' site',
            ...$overrides,
        ]);
    }

    private function respond(Site $site, int $count, int $rating, string $issue): void
    {
        for ($i = 0; $i < $count; $i++) {
            SurveyResponse::factory()->create([
                'site_id' => $site->id,
                'supplier_id' => $this->supplier->id,
                'overall_rating' => $rating,
                'issue_category' => $issue,
            ]);
        }
    }

    private function radioSamples(
        Site $site,
        int $count,
        ?int $apLow,
        int $wireless,
        ?int $combinedLow = null,
        ?string $error = null,
        int $hoursAgo = 12,
    ): void {
        for ($i = 0; $i < $count; $i++) {
            SpeedSiteSample::create([
                'site_id' => $site->id,
                'captured_at' => Carbon::now()->subHours($hoursAgo)->subMinutes($i * 5),
                'client_count' => $wireless,
                'wireless_count' => $wireless,
                'wired_count' => 0,
                'low_rate_wireless_count' => $combinedLow ?? $apLow ?? 0,
                'ap_low_wireless_count' => $apLow,
                'client_low_wireless_count' => $combinedLow ?? $apLow ?? 0,
                'error' => $error,
            ]);
        }
    }

    /** @return array<string, mixed> */
    private function cardFor(Site $site): array
    {
        $cards = app(SiteHealth::class)->cards($this->user);

        foreach ($cards as $card) {
            if ($card['site']->id === $site->id) {
                return $card;
            }
        }

        $this->fail('No health card for site '.$site->site_code);
    }
}

<?php

namespace App\Services\Sites;

use App\Models\Site;
use App\Models\SiteAction;
use App\Models\SpeedSiteSample;
use App\Models\SurveyResponse;
use App\Models\User;
use Illuminate\Support\Collection;

/**
 * Calculates the same per-site health record for the performance map and the
 * action-required queue.
 *
 * Thresholds were calibrated against the live distributions in December 2026:
 * only a couple of sites had any survey responses, the median site had about
 * 30% of wireless client-samples at a basic AP -> client rate over seven
 * days, and controller errors were absent in the preceding week. The score
 * therefore separates three questions instead of blending them into one
 * opaque verdict:
 *
 * - Survey evidence, shrunk toward the network average (-3.8) when the rated
 *   sample is small, and only called severe once the sample is meaningful.
 * - Seven days of radio evidence, using the AP -> client low-rate share.
 *   The older combined either-direction count is the fallback until the
 *   directional counters have accumulated, with looser thresholds because
 *   it fires on slow client uplinks too.
 * - Missing evidence, which is reported as "nodata" rather than scored as
 *   either good or bad.
 */
class SiteHealth
{
    /** Prior average rating used to shrink small samples. */
    private const PRIOR_RATING = 3.8;

    /** Minimum 7-day samples before the radio share is treated as evidence. */
    private const MIN_RADIO_SAMPLES = 20;

    /** AP -> client low-rate share thresholds (calibrated Dec 2026). */
    private const AP_LOW_WARNING_PCT = 25.0;

    private const AP_LOW_CRITICAL_PCT = 50.0;

    /** Combined either-direction fallback thresholds, shifted up to match its wider net. */
    private const COMBINED_LOW_WARNING_PCT = 40.0;

    private const COMBINED_LOW_CRITICAL_PCT = 65.0;

    /** Controller failures across the week needed before a site is critical. */
    private const ERROR_CRITICAL_PCT = 50.0;

    /**
     * @return array<int, array<string, mixed>>
     */
    public function cards(User $user): array
    {
        $sites = Site::query()
            ->visibleTo($user)
            ->with('supplier:id,name')
            ->orderBy('site_code')
            ->get();

        $siteIds = $sites->pluck('id');
        $responses = SurveyResponse::query()
            ->visibleTo($user)
            ->whereIn('site_id', $siteIds)
            ->get(['site_id', 'overall_rating', 'issue_category']);

        $responseStats = $responses->groupBy('site_id')->map(function (Collection $rows): array {
            $rated = $rows->whereNotNull('overall_rating');
            $total = $rows->count();
            $noIssue = config('reporting.no_issue_categories', ['none']);
            $withResponse = $rows->whereNotNull('issue_category');
            $issues = $withResponse->filter(fn (SurveyResponse $row): bool => ! in_array($row->issue_category, $noIssue, true))->count();

            return [
                'responses' => $total,
                'rated' => $rated->count(),
                'average_rating' => $rated->isEmpty() ? null : round((float) $rated->avg('overall_rating'), 2),
                'issue_count' => $issues,
                'issue_rate' => $total === 0 ? null : round($issues / $total * 100, 1),
            ];
        });

        $latestTimes = SpeedSiteSample::query()
            ->whereIn('site_id', $siteIds)
            ->selectRaw('site_id, MAX(captured_at) as latest_at')
            ->groupBy('site_id')
            ->pluck('latest_at', 'site_id');

        $latestSamples = $latestTimes->isEmpty()
            ? collect()
            : SpeedSiteSample::query()
                ->whereIn('site_id', $siteIds)
                ->whereIn('captured_at', $latestTimes->values())
                ->get()
                ->unique('site_id')
                ->keyBy('site_id');

        // Seven days of radio evidence per site. A single five-minute snapshot
        // is weather, not climate: one slow moment must not flag a location.
        $radioAgg = SpeedSiteSample::query()
            ->whereIn('site_id', $siteIds)
            ->where('captured_at', '>=', now()->subDays(7))
            ->selectRaw('site_id,
                COUNT(*) as samples_count,
                SUM(CASE WHEN error IS NOT NULL THEN 1 ELSE 0 END) as error_count,
                COALESCE(SUM(wireless_count), 0) as wireless_sum,
                COALESCE(SUM(low_rate_wireless_count), 0) as low_sum,
                SUM(ap_low_wireless_count) as ap_low_sum,
                SUM(CASE WHEN ap_low_wireless_count IS NOT NULL THEN wireless_count END) as ap_wireless_sum,
                COUNT(ap_low_wireless_count) as ap_samples_count')
            ->groupBy('site_id')
            ->get()
            ->keyBy('site_id');

        $cards = [];

        foreach ($sites as $site) {
            $responseForSite = $responseStats->get($site->id, ['responses' => 0, 'rated' => 0, 'average_rating' => null, 'issue_count' => 0, 'issue_rate' => null]);
            $sample = $latestSamples->get($site->id);
            $average = $responseForSite['average_rating'];
            $issueRate = $responseForSite['issue_rate'];
            $lowRate = $sample?->low_rate_wireless_count ?? 0;
            $sampleError = $sample?->error;

            $rated = (int) $responseForSite['rated'];
            $responsesCount = (int) $responseForSite['responses'];
            $minSample = max(1, (int) config('reporting.minimum_sample_size', 10));

            // --- Survey evidence, shrunk toward the network average. ---
            // One angry answer must not outweigh silence, and a hundred
            // answers at 3.9 must not be dragged to a warning by the prior.
            $adjustedAverage = $rated > 0 && $average !== null
                ? round((($average * $rated) + (self::PRIOR_RATING * $minSample)) / ($rated + $minSample), 2)
                : null;
            $surveySufficient = $rated >= $minSample;
            $surveySevere = $surveySufficient && $adjustedAverage !== null
                && ($adjustedAverage < 3.0 || ($issueRate !== null && $issueRate >= 50));
            $surveyModerate = ($surveySufficient && $adjustedAverage !== null
                    && ($adjustedAverage < 3.5 || ($issueRate !== null && $issueRate > 25)))
                // An extreme small sample is worth a look, but it is not proof.
                || ($rated > 0 && $rated < $minSample && $average !== null && $average <= 2.0);
            // --- Radio evidence over the last seven days. ---
            $agg = $radioAgg->get($site->id);
            $radioSamples = (int) ($agg?->samples_count ?? 0);
            $errorRate = $radioSamples > 0 && $agg !== null
                ? round(100 * (int) $agg->error_count / $radioSamples, 1)
                : null;

            $lowPct = null;
            $lowSource = null;

            if ($agg !== null && $radioSamples >= self::MIN_RADIO_SAMPLES) {
                $apWirelessSum = (int) ($agg->ap_wireless_sum ?? 0);

                if ((int) $agg->ap_samples_count >= self::MIN_RADIO_SAMPLES && $apWirelessSum > 0) {
                    $lowPct = round(100 * (int) $agg->ap_low_sum / $apWirelessSum, 1);
                    $lowSource = 'ap7d';
                } elseif ((int) $agg->wireless_sum > 0) {
                    $lowPct = round(100 * (int) $agg->low_sum / (int) $agg->wireless_sum, 1);
                    $lowSource = 'combined7d';
                }
            }

            [$lowWarningPct, $lowCriticalPct] = $lowSource === 'combined7d'
                ? [self::COMBINED_LOW_WARNING_PCT, self::COMBINED_LOW_CRITICAL_PCT]
                : [self::AP_LOW_WARNING_PCT, self::AP_LOW_CRITICAL_PCT];

            $radioSevere = $lowPct !== null && $lowPct >= $lowCriticalPct;
            $radioModerate = $lowPct !== null && $lowPct >= $lowWarningPct;
            $errorSevere = $errorRate !== null && $errorRate >= self::ERROR_CRITICAL_PCT;

            $hasSurvey = $responsesCount > 0;
            $hasRadioEvidence = $lowPct !== null;
            $hasEvidence = $hasSurvey || $hasRadioEvidence;
            $hasPortal = $site->portal_last_seen_at !== null;

            $health = match (true) {
                ! $hasEvidence => 'nodata',
                $surveySevere, $radioSevere, $errorSevere,
                $surveyModerate && $radioModerate => 'critical',
                $surveyModerate, $radioModerate => 'warning',
                default => 'good',
            };

            $reasons = [];

            if ($surveySevere || $surveyModerate) {
                $reasons[] = $adjustedAverage !== null
                    ? sprintf('Average rating %s/5 (adjusted %s, n=%d)', $average, $adjustedAverage, $rated)
                    : '';
            }

            if ($issueRate !== null && ($surveySevere || $surveyModerate) && $issueRate > 25) {
                $reasons[] = sprintf('Connection problems in %s%% of responses', $issueRate);
            }

            if ($radioSevere || $radioModerate) {
                $reasons[] = sprintf('%s%% of wireless samples at basic AP → client rates (7 days)', $lowPct);
            }

            if ($errorSevere) {
                $reasons[] = sprintf('Controller unreachable in %s%% of samples (7 days)', $errorRate);
            }

            $reasons = array_values(array_filter($reasons));

            // Score only over the evidence that exists, renormalised to 100.
            // A site with only radio evidence is scored on radio evidence,
            // not silently handed half marks for a survey nobody answered.
            $components = [];

            if ($adjustedAverage !== null) {
                $components[] = [50, $adjustedAverage / 5];
            }

            if ($issueRate !== null) {
                $components[] = [30, max(0, 1 - ($issueRate / 100))];
            }

            if ($lowPct !== null) {
                $components[] = [20, max(0, 1 - ($lowPct / 100))];
            }

            $availableWeight = array_sum(array_column($components, 0));
            $earned = array_sum(array_map(
                fn (array $component): float => $component[0] * $component[1],
                $components,
            ));
            $score = $availableWeight > 0 ? (int) round(100 * $earned / $availableWeight) : 0;

            $searchable = mb_strtolower(implode(' ', array_filter([
                $site->site_code,
                $site->name,
                $site->municipality,
                $site->province,
                $site->supplier?->name,
            ])));

            $cards[] = [
                'site' => $site,
                'supplier' => $site->supplier?->name,
                'responses' => $responseForSite['responses'],
                'rated' => $responseForSite['rated'],
                'average_rating' => $average,
                'issue_rate' => $issueRate,
                'portal_seen' => $hasPortal,
                'low_rate' => $lowRate,
                'low_rate_pct' => $lowPct,
                'low_rate_source' => $lowSource,
                'radio_samples_7d' => $radioSamples,
                'error_rate_7d' => $errorRate,
                'adjusted_average_rating' => $adjustedAverage,
                'reasons' => $reasons,
                'sample_error' => $sampleError,
                'score' => $score,
                'health' => $health,
                'searchable' => $searchable,
            ];
        }

        usort($cards, fn (array $a, array $b): int => $this->rank($a['health']) <=> $this->rank($b['health']) ?: $a['score'] <=> $b['score'] ?: strcmp($a['site']->site_code, $b['site']->site_code));

        return $cards;
    }

    /**
     * Attach operational action state to an already-calculated card array.
     *
     * @param  array<int, array<string, mixed>>  $cards
     * @return array<int, array<string, mixed>>
     */
    public function withActions(array $cards): array
    {
        $siteIds = collect($cards)->map(fn (array $card): int => (int) $card['site']->id)->all();

        if ($siteIds === []) {
            return $cards;
        }

        $actions = SiteAction::query()
            ->with('owner:id,name')
            ->whereIn('site_id', $siteIds)
            ->get()
            ->keyBy('site_id');

        foreach ($cards as &$card) {
            $action = $actions->get((int) $card['site']->id);

            $card['action'] = $action === null ? null : [
                'id' => $action->id,
                'owner' => $action->owner?->name,
                'status' => $action->status->value,
                'status_label' => $action->status->label(),
                'due_date' => $action->due_date?->format('Y-m-d'),
            ];
        }

        unset($card);

        return $cards;
    }

    public function rank(string $health): int
    {
        return match ($health) {
            'critical' => 0,
            'warning' => 1,
            'good' => 2,
            'nodata' => 3,
            default => 4,
        };
    }
}

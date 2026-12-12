<?php

namespace App\Services\Recap;

use App\Models\ActivityRouteFingerprint;
use App\Models\BestEffort;
use App\Models\RouteCluster;
use App\Models\SegmentEffort;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Support\Collection;

/**
 * @phpstan-type RecapBestEffortItem array{
 *     id: int,
 *     activity_id: int,
 *     activity_name: string,
 *     sport: string,
 *     sport_label: string,
 *     accent_hex: string,
 *     distance_key: string,
 *     distance_label: string,
 *     distance_meters: float,
 *     elapsed_seconds: float,
 *     previous_best_seconds: ?float,
 *     improvement_seconds: ?float,
 *     achieved_at: string,
 *     is_all_time_pr: bool
 * }
 * @phpstan-type RecapRepeatedRoute array{
 *     id: int,
 *     name: string,
 *     place_label: ?string,
 *     sport_category: string,
 *     sport_label: string,
 *     accent_hex: string,
 *     distance_meters: float,
 *     elevation_gain: ?float,
 *     visits_in_year: int,
 *     is_loop: bool,
 *     encoded_polyline: ?string
 * }
 * @phpstan-type RecapSegmentPrItem array{
 *     id: int,
 *     segment_id: int,
 *     segment_name: string,
 *     climb_category: ?string,
 *     activity_id: int,
 *     elapsed_seconds: float
 * }
 * @phpstan-type RecapMilestonesPayload array{
 *     all_time_prs_count: int,
 *     best_efforts: list<RecapBestEffortItem>,
 *     matched_routes_completed: int,
 *     most_repeated_route: ?RecapRepeatedRoute,
 *     segment_prs_count: int,
 *     segment_efforts_count: int,
 *     segment_prs: list<RecapSegmentPrItem>
 * }
 */
class RecapMilestoneBuilder
{
    /**
     * @var array<string, int>
     */
    private const array DISTANCE_PRIORITY = [
        'marathon' => 1,
        'half_marathon' => 2,
        '10k' => 3,
        '5k' => 4,
        '100k' => 5,
        '80k' => 6,
        '50k' => 7,
        '40k' => 8,
        '1mi' => 9,
        '1k' => 10,
        '20k' => 11,
        '15k' => 12,
        '10mi' => 13,
        '30k' => 14,
        '2mi' => 15,
        'half_mile' => 16,
        '400m' => 17,
    ];

    public function __construct(
        private readonly RecapSportMetaResolver $sportMeta,
    ) {}

    /**
     * @return RecapMilestonesPayload
     */
    public function build(string $yearStart, string $yearEnd): array
    {
        [$bestEfforts, $allTimePrsCount] = $this->buildBestEfforts($yearStart, $yearEnd);
        [$matchedRoutesCompleted, $mostRepeatedRoute] = $this->buildRouteMilestones($yearStart, $yearEnd);
        [$segmentPrsCount, $segmentEffortsCount, $segmentPrs] = $this->buildSegmentMilestones($yearStart, $yearEnd);

        return [
            'all_time_prs_count' => $allTimePrsCount,
            'best_efforts' => $bestEfforts,
            'matched_routes_completed' => $matchedRoutesCompleted,
            'most_repeated_route' => $mostRepeatedRoute,
            'segment_prs_count' => $segmentPrsCount,
            'segment_efforts_count' => $segmentEffortsCount,
            'segment_prs' => $segmentPrs,
        ];
    }

    /**
     * Pick the fastest effort per (sport, distance) within the year and flag it as an all-time PR when it
     * beat every earlier effort ("PR at the time"), so later improvements never rewrite history.
     *
     * @return array{0: list<RecapBestEffortItem>, 1: int}
     */
    private function buildBestEfforts(string $yearStart, string $yearEnd): array
    {
        $yearEfforts = BestEffort::query()
            ->whereHas('activity')
            ->with(['activity:id,name,sport_category,sport_discipline,discipline_override,started_at_local'])
            ->where('is_excluded', false)
            ->where('achieved_at', '>=', $yearStart)
            ->where('achieved_at', '<', $yearEnd)
            ->orderBy('achieved_at')
            ->orderBy('id')
            ->get();

        if ($yearEfforts->isEmpty()) {
            return [[], 0];
        }

        $priorRows = BestEffort::query()
            ->toBase()
            ->join('activities', 'activities.id', '=', 'best_efforts.activity_id')
            ->selectRaw('best_efforts.sport, best_efforts.distance_key, MIN(COALESCE(best_efforts.override_seconds, best_efforts.elapsed_seconds)) as min_seconds')
            ->whereNull('activities.excluded_at')
            ->where('best_efforts.is_excluded', false)
            ->where('best_efforts.achieved_at', '<', $yearStart)
            ->whereRaw('COALESCE(best_efforts.override_seconds, best_efforts.elapsed_seconds) > 0')
            ->groupBy('best_efforts.sport', 'best_efforts.distance_key')
            ->get();

        /** @var array<string, float> $priorMinByPair */
        $priorMinByPair = [];

        foreach ($priorRows as $row) {
            if (! is_string($row->sport) || ! is_string($row->distance_key) || ! is_numeric($row->min_seconds)) {
                continue;
            }

            $priorMinByPair[$row->sport.'|'.$row->distance_key] = (float) $row->min_seconds;
        }

        /** @var array<string, BestEffort> $fastestInYearByPair */
        $fastestInYearByPair = [];

        foreach ($yearEfforts as $effort) {
            $pairKey = $effort->sport.'|'.$effort->distance_key;
            $seconds = $effort->effectiveSeconds();

            if ($seconds <= 0.0) {
                continue;
            }

            if (
                ! isset($fastestInYearByPair[$pairKey])
                || $seconds < $fastestInYearByPair[$pairKey]->effectiveSeconds()
            ) {
                $fastestInYearByPair[$pairKey] = $effort;
            }
        }

        $items = [];
        $allTimePrsCount = 0;

        foreach ($fastestInYearByPair as $pairKey => $effort) {
            $seconds = $effort->effectiveSeconds();
            $priorMin = $priorMinByPair[$pairKey] ?? null;
            $isAllTimePr = $priorMin === null || $seconds < $priorMin;

            if ($isAllTimePr) {
                $allTimePrsCount++;
            }

            $sportEntry = $this->sportMeta->registry()->get($effort->sport)
                ?? $this->sportMeta->registry()->get($effort->activity->sport_category);
            $distanceLabel = BestEffort::distanceLabel($effort->distance_key);

            $previousBestSeconds = $priorMin !== null ? round($priorMin, 1) : null;
            $improvementSeconds = ($isAllTimePr && $priorMin !== null && $priorMin > $seconds)
                ? round($priorMin - $seconds, 1)
                : null;

            $items[] = [
                'id' => $effort->id,
                'activity_id' => $effort->activity_id,
                'activity_name' => $effort->activity->name !== '' ? $effort->activity->name : 'Activity',
                'sport' => $effort->sport,
                'sport_label' => $sportEntry['label'] ?? ucfirst(str_replace('_', ' ', $effort->sport)),
                'accent_hex' => $sportEntry['accent_hex'] ?? '#10b981',
                'distance_key' => $effort->distance_key,
                'distance_label' => $distanceLabel,
                'distance_meters' => round((float) $effort->distance_meters, 1),
                'elapsed_seconds' => round($seconds, 1),
                'previous_best_seconds' => $previousBestSeconds,
                'improvement_seconds' => $improvementSeconds,
                'achieved_at' => $effort->achieved_at->format('Y-m-d'),
                'is_all_time_pr' => $isAllTimePr,
            ];
        }

        usort($items, static function (array $a, array $b): int {
            if ($a['is_all_time_pr'] !== $b['is_all_time_pr']) {
                return $a['is_all_time_pr'] ? -1 : 1;
            }

            $prioA = self::DISTANCE_PRIORITY[$a['distance_key']] ?? 99;
            $prioB = self::DISTANCE_PRIORITY[$b['distance_key']] ?? 99;

            if ($prioA !== $prioB) {
                return $prioA <=> $prioB;
            }

            return $b['distance_meters'] <=> $a['distance_meters'];
        });

        return [array_slice($items, 0, 10), $allTimePrsCount];
    }

    /**
     * @return array{0: int, 1: ?RecapRepeatedRoute}
     */
    private function buildRouteMilestones(string $yearStart, string $yearEnd): array
    {
        $rows = ActivityRouteFingerprint::query()
            ->toBase()
            ->join('activities', 'activities.id', '=', 'activity_route_fingerprints.activity_id')
            ->join('route_clusters', 'route_clusters.id', '=', 'activity_route_fingerprints.route_cluster_id')
            ->selectRaw('activity_route_fingerprints.route_cluster_id as cluster_id, COUNT(*) as visits_in_year')
            ->whereNull('activities.excluded_at')
            ->where('activity_route_fingerprints.is_unlinked', false)
            ->whereNotNull('activity_route_fingerprints.route_cluster_id')
            ->where('route_clusters.activity_count', '>=', 2)
            ->where('activities.started_at_local', '>=', $yearStart)
            ->where('activities.started_at_local', '<', $yearEnd)
            ->groupBy('activity_route_fingerprints.route_cluster_id')
            ->orderByDesc('visits_in_year')
            ->get();

        if ($rows->isEmpty()) {
            return [0, null];
        }

        $matchedRoutesCompleted = $rows->count();
        $clusterIds = $rows->map(static fn (object $r): int => (int) $r->cluster_id)->all();

        /** @var Collection<int, RouteCluster> $clusters */
        $clusters = RouteCluster::query()
            ->whereIn('id', $clusterIds)
            ->get()
            ->keyBy('id');

        $candidates = [];

        foreach ($rows as $row) {
            $cluster = $clusters->get((int) $row->cluster_id);

            if ($cluster === null) {
                continue;
            }

            $candidates[] = [
                'cluster' => $cluster,
                'visits_in_year' => (int) $row->visits_in_year,
            ];
        }

        if ($candidates === []) {
            return [$matchedRoutesCompleted, null];
        }

        usort($candidates, static function (array $a, array $b): int {
            $visitCmp = $b['visits_in_year'] <=> $a['visits_in_year'];

            if ($visitCmp !== 0) {
                return $visitCmp;
            }

            $distCmp = $b['cluster']->distance_meters <=> $a['cluster']->distance_meters;

            if ($distCmp !== 0) {
                return $distCmp;
            }

            return $a['cluster']->id <=> $b['cluster']->id;
        });

        /** @var RouteCluster $topCluster */
        $topCluster = $candidates[0]['cluster'];
        $topMeta = $this->sportMeta->resolveMeta($this->sportMeta->normalizeCategory($topCluster->sport_category));

        return [
            $matchedRoutesCompleted,
            [
                'id' => $topCluster->id,
                'name' => $topCluster->displayName(),
                'place_label' => $topCluster->place_label,
                'sport_category' => $topCluster->sport_category,
                'sport_label' => $topMeta['label'],
                'accent_hex' => $topMeta['accent_hex'],
                'distance_meters' => round((float) $topCluster->distance_meters, 1),
                'elevation_gain' => $topCluster->elevation_gain !== null ? round((float) $topCluster->elevation_gain, 1) : null,
                'visits_in_year' => $candidates[0]['visits_in_year'],
                'is_loop' => $topCluster->is_loop,
                'encoded_polyline' => $topCluster->encoded_polyline,
            ],
        ];
    }

    /**
     * Count segment PRs using "PR at the time" semantics so past years retain PRs later beaten.
     *
     * @return array{0: int, 1: int, 2: list<RecapSegmentPrItem>}
     */
    private function buildSegmentMilestones(string $yearStart, string $yearEnd): array
    {
        $yearEffortsQuery = SegmentEffort::query()
            ->whereHas('activity')
            ->where('started_at_local', '>=', $yearStart)
            ->where('started_at_local', '<', $yearEnd);

        $yearEfforts = (clone $yearEffortsQuery)
            ->select(['id', 'segment_id', 'activity_id', 'started_at_local', 'elapsed_seconds', 'distance_meters', 'elevation_gain'])
            ->orderBy('started_at_local')
            ->orderBy('id')
            ->get();

        $totalEfforts = $yearEfforts->count();

        if ($totalEfforts === 0) {
            return [0, 0, []];
        }

        /** @var array<int, float> $bestSecondsBySegment */
        $bestSecondsBySegment = SegmentEffort::query()
            ->toBase()
            ->join('activities', 'activities.id', '=', 'segment_efforts.activity_id')
            ->selectRaw('segment_efforts.segment_id, MIN(segment_efforts.elapsed_seconds) as best_seconds')
            ->whereNull('activities.excluded_at')
            ->where('segment_efforts.started_at_local', '<', $yearStart)
            ->where('segment_efforts.elapsed_seconds', '>', 0)
            ->whereIn('segment_efforts.segment_id', (clone $yearEffortsQuery)->select('segment_id'))
            ->groupBy('segment_efforts.segment_id')
            ->pluck('best_seconds', 'segment_id')
            ->map(static fn (mixed $seconds): float => (float) $seconds)
            ->all();

        /** @var array<int, SegmentEffort> $latestPrBySegment */
        $latestPrBySegment = [];

        foreach ($yearEfforts as $effort) {
            $seconds = (float) $effort->elapsed_seconds;

            if ($seconds <= 0.0) {
                continue;
            }

            $priorBest = $bestSecondsBySegment[$effort->segment_id] ?? null;

            if ($priorBest === null || $seconds < $priorBest) {
                $latestPrBySegment[$effort->segment_id] = $effort;
                $bestSecondsBySegment[$effort->segment_id] = $seconds;
            }
        }

        $prCount = count($latestPrBySegment);

        if ($prCount === 0) {
            return [0, $totalEfforts, []];
        }

        $prEfforts = array_values($latestPrBySegment);

        usort($prEfforts, static function (SegmentEffort $a, SegmentEffort $b): int {
            $gainCmp = ($b->elevation_gain ?? -INF) <=> ($a->elevation_gain ?? -INF);

            if ($gainCmp !== 0) {
                return $gainCmp;
            }

            return $b->distance_meters <=> $a->distance_meters;
        });

        $topPrEfforts = (new EloquentCollection(array_slice($prEfforts, 0, 4)))
            ->load(['segment:id,name,name_override,climb_category']);

        $items = [];

        foreach ($topPrEfforts as $effort) {
            $items[] = [
                'id' => $effort->id,
                'segment_id' => $effort->segment_id,
                'segment_name' => $effort->segment->displayName(),
                'climb_category' => $effort->segment->climb_category,
                'activity_id' => $effort->activity_id,
                'elapsed_seconds' => round((float) $effort->elapsed_seconds, 1),
            ];
        }

        return [$prCount, $totalEfforts, $items];
    }
}

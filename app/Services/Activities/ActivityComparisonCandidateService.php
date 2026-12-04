<?php

namespace App\Services\Activities;

use App\Models\Activity;
use App\Models\BestEffort;
use App\Support\SportRegistry;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Facades\DB;

/**
 * Searches, filters, sorts, and suggests candidate activities for side-by-side comparison.
 *
 * Uses SQLite window functions + SportRegistry canonical scoping so effort rankings, HR,
 * and deduplication match the Endurance PR boards without loading the archive into PHP.
 *
 * @phpstan-type MatchedEffortSummary array{
 *     distance_key: string,
 *     label: string,
 *     effective_seconds: float,
 *     avg_hr: ?int,
 *     rank: ?int
 * }
 * @phpstan-type ComparisonCandidate array{
 *     id: int,
 *     name: string,
 *     started_at_local: string,
 *     sport_category: string,
 *     effective_discipline: ?string,
 *     is_indoor: bool,
 *     location_name: ?string,
 *     distance_meters: float,
 *     duration_seconds: float,
 *     avg_speed: ?float,
 *     avg_hr: ?int,
 *     has_streams: bool,
 *     is_favorite: bool,
 *     is_pr: bool,
 *     elevation_gain: ?float,
 *     avg_power: ?float,
 *     matched_effort: ?MatchedEffortSummary,
 *     same_route: bool,
 *     suggestion_tag: ?string
 * }
 * @phpstan-type CandidateEffortOption array{
 *     key: string,
 *     label: string,
 *     distance_meters: float,
 *     count: int
 * }
 * @phpstan-type CandidateFilterOptions array{
 *     available_years: list<int>,
 *     available_efforts: list<CandidateEffortOption>,
 *     available_sports: list<array{key: string, label: string, count: int}>,
 *     baseline_route_cluster_id: ?int,
 *     baseline_route_cluster_name: ?string,
 *     baseline_route_attempt_count: int,
 *     baseline_route_remaining_count: int,
 *     baseline_effort_keys: list<string>,
 *     total_matching_sport: int
 * }
 * @phpstan-type CandidateSearchFacets array{
 *     available_years: list<int>,
 *     available_efforts: list<CandidateEffortOption>,
 *     baseline_route_remaining_count: int
 * }
 * @phpstan-type CandidateSuggestionGroup array{
 *     key: string,
 *     title: string,
 *     subtitle: string,
 *     effort_key: ?string,
 *     effort_label: ?string,
 *     items: list<ComparisonCandidate>
 * }
 */
class ActivityComparisonCandidateService
{
    public const int DEFAULT_PER_PAGE = 25;

    public const int MAX_PER_PAGE = 50;

    /**
     * Relative distance tolerance for "Similar distance" filtering (±15%).
     */
    private const float SIMILAR_DISTANCE_RATIO = 0.15;

    /**
     * Relative distance tolerance for "Similar pace & distance" smart suggestions (±20%).
     */
    private const float SUGGESTION_DISTANCE_RATIO = 0.20;

    /**
     * @var array<string, string>
     */
    public const array DISTANCE_LABELS = [
        '400m' => '400m',
        'half_mile' => '½ Mile',
        '1k' => '1K',
        '1mi' => '1 Mile',
        '2mi' => '2 Miles',
        '5k' => '5K',
        '10k' => '10K',
        '15k' => '15K',
        '10mi' => '10 Miles',
        '20k' => '20K',
        'half_marathon' => 'Half Marathon',
        '30k' => '30K',
        '40k' => '40K',
        'marathon' => 'Marathon',
        '50k' => '50K',
        '80k' => '80K',
        '100k' => '100K',
    ];

    public function __construct(
        private readonly SportRegistry $sports,
    ) {}

    public static function distanceLabel(string $distanceKey): string
    {
        return self::DISTANCE_LABELS[$distanceKey]
            ?? strtoupper(str_replace('_', ' ', $distanceKey));
    }

    public function sportLabel(string $sportKey): string
    {
        $meta = $this->sports->get($sportKey);

        if ($meta !== null) {
            return $meta['label'];
        }

        return ucfirst(str_replace('_', ' ', $sportKey));
    }

    /**
     * Resolve the Endurance PR board key an activity belongs to (honoring trail & cycling discipline rules).
     */
    public function resolveBoardKeyForActivity(Activity $activity): string
    {
        $config = $this->sports->resolvedConfig();
        $discipline = $activity->effectiveDiscipline();

        if ($activity->sport_category === 'running') {
            if ($discipline === 'trail' && ! $config['best_efforts']['trail_in_running_prs']) {
                return 'trail_running';
            }

            return 'running';
        }

        if ($activity->sport_category === 'biking') {
            return match ($discipline) {
                'road' => 'road_cycling',
                'gravel' => 'gravel_cycling',
                'mtb' => 'mtb_cycling',
                'ebike' => 'ebike_cycling',
                default => 'cycling',
            };
        }

        return $activity->sport_category;
    }

    /**
     * Fetch up to $limit recent activities (filtered to baseline sport_category when selected).
     *
     * @param  list<int>  $selectedIds
     * @return list<ComparisonCandidate>
     */
    public function recentCandidates(array $selectedIds, ?string $sportCategory, int $limit = 40): array
    {
        $query = $this->baseCandidateQuery()
            ->orderByDesc('activities.started_at_local')
            ->orderByDesc('activities.id')
            ->limit($limit);

        if ($sportCategory !== null) {
            $query->where('activities.sport_category', $sportCategory);
        }

        if ($selectedIds !== []) {
            $query->whereNotIn('activities.id', $selectedIds);
        }

        return $this->mapActivities(array_values($query->get()->all()));
    }

    /**
     * Server-backed candidate search across the athlete's entire activity archive.
     *
     * @param  array{
     *     exclude_ids?: list<int>,
     *     baseline_id?: ?int,
     *     search?: ?string,
     *     sport?: ?string,
     *     year?: ?int,
     *     from?: ?string,
     *     to?: ?string,
     *     min_distance_m?: ?float,
     *     max_distance_m?: ?float,
     *     similar_distance?: bool,
     *     min_hr?: ?int,
     *     max_hr?: ?int,
     *     effort?: ?string,
     *     pr_only?: bool,
     *     has_streams?: bool,
     *     favorite?: bool,
     *     same_route?: bool,
     *     indoor?: string,
     *     sort?: string,
     *     page?: int,
     *     per_page?: int
     * }  $filters
     * @return array{
     *     data: list<ComparisonCandidate>,
     *     meta: array{
     *         current_page: int,
     *         last_page: int,
     *         per_page: int,
     *         total: int,
     *         has_more: bool
     *     },
     *     facets: CandidateSearchFacets
     * }
     */
    public function search(array $filters): array
    {
        $excludeIds = $filters['exclude_ids'] ?? [];
        $baselineId = $filters['baseline_id'] ?? null;
        $search = isset($filters['search']) && trim($filters['search']) !== '' ? trim($filters['search']) : null;
        $rawSport = isset($filters['sport']) && trim($filters['sport']) !== '' ? trim($filters['sport']) : null;
        $year = $filters['year'] ?? null;
        $from = $filters['from'] ?? null;
        $to = $filters['to'] ?? null;
        $minDistanceM = $filters['min_distance_m'] ?? null;
        $maxDistanceM = $filters['max_distance_m'] ?? null;
        $similarDistance = (bool) ($filters['similar_distance'] ?? false);
        $minHr = $filters['min_hr'] ?? null;
        $maxHr = $filters['max_hr'] ?? null;
        $effortKey = isset($filters['effort']) && trim($filters['effort']) !== '' ? trim($filters['effort']) : null;
        $prOnly = (bool) ($filters['pr_only'] ?? false);
        $hasStreams = (bool) ($filters['has_streams'] ?? false);
        $favorite = (bool) ($filters['favorite'] ?? false);
        $sameRoute = (bool) ($filters['same_route'] ?? false);
        $indoor = $filters['indoor'] ?? 'all';
        $sort = $filters['sort'] ?? 'recent';
        $page = max(1, (int) ($filters['page'] ?? 1));
        $perPage = min(self::MAX_PER_PAGE, max(5, (int) ($filters['per_page'] ?? self::DEFAULT_PER_PAGE)));

        $baseline = $baselineId !== null
            ? Activity::query()->with('routeFingerprint')->find($baselineId)
            : null;
        $baselineFingerprint = $baseline?->routeFingerprint;
        $baselineRouteClusterId = ($baselineFingerprint !== null && ! $baselineFingerprint->is_unlinked)
            ? $baselineFingerprint->route_cluster_id
            : null;

        // Explicit 'all' stays 'all'; omitted sport defaults to baseline's sport if present.
        $effectiveSport = $rawSport ?? $baseline?->sport_category;
        $boardKey = $this->resolveBoardKeyForFilter($rawSport, $baseline);
        $effortSports = $boardKey !== null ? $this->sports->bestEffortSportsFor($boardKey) : null;

        $query = $this->baseCandidateQuery();

        if ($excludeIds !== []) {
            $query->whereNotIn('activities.id', $excludeIds);
        }

        if ($search !== null) {
            $this->applyUnicodeSearch($query, $search);
        }

        if ($rawSport !== null && $rawSport !== 'all') {
            $this->applySportFilter($query, $rawSport);
        }

        if ($indoor === 'indoor') {
            $query->where('activities.is_indoor', true);
        } elseif ($indoor === 'outdoor') {
            $query->where('activities.is_indoor', false);
        }

        if ($year !== null) {
            $query->whereBetween('activities.started_at_local', [
                sprintf('%04d-01-01 00:00:00', $year),
                sprintf('%04d-12-31 23:59:59', $year),
            ]);
        } else {
            if ($from !== null) {
                $query->where('activities.started_at_local', '>=', $from.' 00:00:00');
            }

            if ($to !== null) {
                $query->where('activities.started_at_local', '<=', $to.' 23:59:59');
            }
        }

        if ($similarDistance && $baseline !== null && $baseline->distance_meters > 0.0) {
            $low = $baseline->distance_meters * (1.0 - self::SIMILAR_DISTANCE_RATIO);
            $high = $baseline->distance_meters * (1.0 + self::SIMILAR_DISTANCE_RATIO);
            $query->whereBetween('activities.distance_meters', [$low, $high]);
        } else {
            if ($minDistanceM !== null) {
                $query->where('activities.distance_meters', '>=', $minDistanceM);
            }

            if ($maxDistanceM !== null) {
                $query->where('activities.distance_meters', '<=', $maxDistanceM);
            }
        }

        if ($minHr !== null) {
            $query->where('activities.avg_hr', '>=', $minHr);
        }

        if ($maxHr !== null) {
            $query->where('activities.avg_hr', '<=', $maxHr);
        }

        if ($favorite) {
            $query->where('activities.is_favorite', true);
        }

        if ($hasStreams) {
            $query->whereExists(function (QueryBuilder $streamSub): void {
                $streamSub->selectRaw('1')
                    ->from('activity_streams')
                    ->whereColumn('activity_streams.activity_id', 'activities.id')
                    ->whereNotNull('activity_streams.series')
                    ->where('activity_streams.series', '!=', '[]');
            });
        }

        if ($sameRoute) {
            if ($baselineRouteClusterId !== null) {
                $query->whereExists(function (QueryBuilder $routeSub) use ($baselineRouteClusterId): void {
                    $routeSub->selectRaw('1')
                        ->from('activity_route_fingerprints')
                        ->whereColumn('activity_route_fingerprints.activity_id', 'activities.id')
                        ->where('activity_route_fingerprints.route_cluster_id', $baselineRouteClusterId)
                        ->where('activity_route_fingerprints.is_unlinked', false);
                });
            } else {
                $query->whereRaw('1 = 0');
            }
        }

        $joinedEffortRank = false;

        if ($effortKey !== null) {
            if ($boardKey !== null && ($effortSports === null || $effortSports === [])) {
                // Selected sport has no best-effort profile -> guaranteed empty result.
                $query->whereRaw('1 = 0');
            } else {
                $rankedEffortSub = $this->buildCanonicalRankedEffortsSubquery(
                    $effortKey,
                    $boardKey,
                    $effortSports,
                );

                $query->joinSub($rankedEffortSub, 'matched_be', 'matched_be.activity_id', '=', 'activities.id');
                $query->addSelect([
                    'matched_be.effort_effective_seconds',
                    'matched_be.effort_avg_hr',
                    'matched_be.effort_rank',
                ]);
                $joinedEffortRank = true;

                if ($prOnly) {
                    if ($boardKey !== null) {
                        $query->where('matched_be.effort_rank', '<=', 10);
                    } else {
                        $query->where('activities.is_pr', true);
                    }
                }
            }
        } elseif ($prOnly) {
            if ($boardKey !== null && $effortSports !== null && $effortSports !== []) {
                $topThreeSub = $this->buildTopThreeEffortActivityIdsSubquery($boardKey, $effortSports);

                $query->where(function (Builder $sub) use ($topThreeSub): void {
                    $sub->where('activities.is_pr', true)
                        ->orWhereIn('activities.id', $topThreeSub);
                });
            } else {
                $query->where('activities.is_pr', true);
            }
        }

        $total = (clone $query)->toBase()->getCountForPagination();
        $lastPage = max(1, (int) ceil($total / $perPage));
        $clampedPage = min($page, $lastPage);

        $this->applySort($query, $sort, $joinedEffortRank ? $effortKey : null, $baseline);

        $rows = array_values(
            $query
                ->forPage($clampedPage, $perPage)
                ->get()
                ->all(),
        );

        $sameRouteIds = $this->resolveSameRouteActivityIds($rows, $baselineRouteClusterId);

        $mapped = $this->mapActivities(
            $rows,
            $joinedEffortRank ? $effortKey : null,
            $boardKey !== null,
            $sameRouteIds,
        );

        $facets = [
            'available_years' => $this->queryAvailableYears($rawSport === 'all' ? null : $effectiveSport),
            'available_efforts' => $this->queryAvailableEfforts($boardKey),
            'baseline_route_remaining_count' => $this->countRouteAttempts($baselineRouteClusterId, $excludeIds),
        ];

        return [
            'data' => $mapped,
            'meta' => [
                'current_page' => $clampedPage,
                'last_page' => $lastPage,
                'per_page' => $perPage,
                'total' => $total,
                'has_more' => $clampedPage < $lastPage,
            ],
            'facets' => $facets,
        ];
    }

    /**
     * Build available filter metadata (years, best-effort distances, sports, route context).
     *
     * @param  list<int>  $selectedIds
     * @return CandidateFilterOptions
     */
    public function filterOptions(?Activity $baseline, array $selectedIds = []): array
    {
        $baselineSport = $baseline?->sport_category;
        $boardKey = $baseline !== null ? $this->resolveBoardKeyForActivity($baseline) : null;

        $availableYears = $this->queryAvailableYears($baselineSport);
        $availableEfforts = $this->queryAvailableEfforts($boardKey);

        $sportRows = Activity::query()
            ->selectRaw('sport_category, COUNT(*) AS cnt')
            ->groupBy('sport_category')
            ->orderByDesc('cnt')
            ->get();

        $availableSports = [];
        $totalMatchingSport = 0;

        foreach ($sportRows as $row) {
            $sportKey = (string) $row->sport_category;
            $count = (int) $row->getAttribute('cnt');

            if ($baselineSport === null || $sportKey === $baselineSport) {
                $totalMatchingSport += $count;
            }

            $availableSports[] = [
                'key' => $sportKey,
                'label' => $this->sportLabel($sportKey),
                'count' => $count,
            ];
        }

        $routeClusterId = null;
        $routeClusterName = null;
        $routeAttemptCount = 0;
        $routeRemainingCount = 0;

        if ($baseline !== null) {
            $fingerprint = $baseline->relationLoaded('routeFingerprint')
                ? $baseline->routeFingerprint
                : $baseline->routeFingerprint()->with('cluster')->first();

            if ($fingerprint !== null && ! $fingerprint->is_unlinked && $fingerprint->route_cluster_id !== null) {
                $routeClusterId = $fingerprint->route_cluster_id;
                $routeClusterName = $fingerprint->cluster?->name;
                $routeAttemptCount = $this->countRouteAttempts($routeClusterId, []);
                $routeRemainingCount = $this->countRouteAttempts($routeClusterId, $selectedIds);
            }
        }

        $baselineEffortKeys = [];

        if ($baseline !== null) {
            $efforts = $baseline->relationLoaded('bestEfforts')
                ? $baseline->bestEfforts
                : $baseline->bestEfforts()->where('is_excluded', false)->get();

            $baselineEffortKeys = array_values(array_unique(
                $efforts
                    ->where('is_excluded', false)
                    ->pluck('distance_key')
                    ->map(static fn (mixed $k): string => (string) $k)
                    ->all(),
            ));
        }

        return [
            'available_years' => $availableYears,
            'available_efforts' => $availableEfforts,
            'available_sports' => $availableSports,
            'baseline_route_cluster_id' => $routeClusterId,
            'baseline_route_cluster_name' => $routeClusterName,
            'baseline_route_attempt_count' => $routeAttemptCount,
            'baseline_route_remaining_count' => $routeRemainingCount,
            'baseline_effort_keys' => $baselineEffortKeys,
            'total_matching_sport' => $totalMatchingSport,
        ];
    }

    /**
     * Empty filter-options shape when all 3 comparison slots are full and picker is disabled.
     *
     * @return CandidateFilterOptions
     */
    public function emptyFilterOptions(): array
    {
        return [
            'available_years' => [],
            'available_efforts' => [],
            'available_sports' => [],
            'baseline_route_cluster_id' => null,
            'baseline_route_cluster_name' => null,
            'baseline_route_attempt_count' => 0,
            'baseline_route_remaining_count' => 0,
            'baseline_effort_keys' => [],
            'total_matching_sport' => 0,
        ];
    }

    /**
     * Build contextual quick-pick suggestion groups for the single-activity / empty state.
     *
     * @param  list<int>  $selectedIds
     * @return list<CandidateSuggestionGroup>
     */
    public function smartSuggestions(?Activity $baseline, array $selectedIds, ?string $preferredEffortKey = null): array
    {
        if ($baseline === null) {
            $recent = $this->recentCandidates($selectedIds, null, 9);

            return $recent === []
                ? []
                : [[
                    'key' => 'recent',
                    'title' => 'Recent Activities',
                    'subtitle' => 'Pick any session to set as your Baseline, or open the full archive picker to filter by date, distance, or PR.',
                    'effort_key' => null,
                    'effort_label' => null,
                    'items' => $recent,
                ]];
        }

        $groups = [];
        $baselineSport = $baseline->sport_category;
        $boardKey = $this->resolveBoardKeyForActivity($baseline);
        $effortSports = $this->sports->bestEffortSportsFor($boardKey);

        // 1. All-Time PRs for the preferred (or longest) non-excluded Best Effort distance
        if ($effortSports !== []) {
            $baselineEfforts = $baseline->relationLoaded('bestEfforts')
                ? $baseline->bestEfforts
                : $baseline->bestEfforts()->where('is_excluded', false)->get();

            $nonExcluded = $baselineEfforts->where('is_excluded', false);
            $headlineEffort = ($preferredEffortKey !== null
                ? $nonExcluded->firstWhere('distance_key', $preferredEffortKey)
                : null)
                ?? $nonExcluded->sortByDesc('distance_meters')->first();

            if ($headlineEffort instanceof BestEffort) {
                $effortKey = $headlineEffort->distance_key;
                $effortLabel = self::distanceLabel($effortKey);

                $rankedSub = $this->buildCanonicalRankedEffortsSubquery($effortKey, $boardKey, $effortSports);

                $prActivities = array_values(
                    $this->baseCandidateQuery()
                        ->whereNotIn('activities.id', $selectedIds)
                        ->joinSub($rankedSub, 'matched_be', 'matched_be.activity_id', '=', 'activities.id')
                        ->addSelect([
                            'matched_be.effort_effective_seconds',
                            'matched_be.effort_avg_hr',
                            'matched_be.effort_rank',
                        ])
                        ->orderBy('matched_be.effort_rank')
                        ->limit(6)
                        ->get()
                        ->all(),
                );

                $mappedPrs = $this->mapActivities(
                    $prActivities,
                    $effortKey,
                    true,
                    [],
                    static function (Activity $act, ?array $matched) use ($effortLabel): string {
                        if ($matched !== null && $matched['rank'] !== null) {
                            return "#{$matched['rank']} {$effortLabel} PR";
                        }

                        return "{$effortLabel} Effort";
                    },
                );

                if ($mappedPrs !== []) {
                    $groups[] = [
                        'key' => 'best_effort_prs',
                        'title' => "All-Time {$effortLabel} PRs",
                        'subtitle' => "Your fastest {$effortLabel} efforts on record — click to compare aligned on the {$effortLabel} window.",
                        'effort_key' => $effortKey,
                        'effort_label' => $effortLabel,
                        'items' => $mappedPrs,
                    ];
                }
            }
        }

        // 2. Same Route attempts (when baseline belongs to a multi-activity route cluster)
        $fingerprint = $baseline->relationLoaded('routeFingerprint')
            ? $baseline->routeFingerprint
            : $baseline->routeFingerprint()->with('cluster')->first();

        if ($fingerprint !== null && ! $fingerprint->is_unlinked && $fingerprint->route_cluster_id !== null) {
            $clusterId = $fingerprint->route_cluster_id;
            $routeActivities = array_values(
                $this->baseCandidateQuery()
                    ->whereNotIn('activities.id', $selectedIds)
                    ->where('activities.duration_seconds', '>', 0)
                    ->whereExists(function (QueryBuilder $routeSub) use ($clusterId): void {
                        $routeSub->selectRaw('1')
                            ->from('activity_route_fingerprints')
                            ->whereColumn('activity_route_fingerprints.activity_id', 'activities.id')
                            ->where('activity_route_fingerprints.route_cluster_id', $clusterId)
                            ->where('activity_route_fingerprints.is_unlinked', false);
                    })
                    ->orderBy('activities.duration_seconds')
                    ->limit(6)
                    ->get()
                    ->all(),
            );

            if ($routeActivities !== []) {
                $fastestOther = $routeActivities[0];
                $baselineDuration = $baseline->duration_seconds > 0.0 ? $baseline->duration_seconds : null;
                $fastestOtherIsPr = $baselineDuration === null || $fastestOther->duration_seconds <= $baselineDuration;
                $sameRouteSet = array_fill_keys(
                    array_map(static fn (Activity $a): int => $a->id, $routeActivities),
                    true,
                );
                $clusterName = $fingerprint->cluster?->name;

                $mappedRoute = $this->mapActivities(
                    $routeActivities,
                    null,
                    false,
                    $sameRouteSet,
                    static function (Activity $act) use ($fastestOther, $fastestOtherIsPr): string {
                        if ($act->id === $fastestOther->id) {
                            return $fastestOtherIsPr ? 'Route PR' : 'Fastest Other';
                        }

                        return 'Same Route';
                    },
                );

                $groups[] = [
                    'key' => 'same_route',
                    'title' => $clusterName !== null ? "Same Route — {$clusterName}" : 'Same Route Attempts',
                    'subtitle' => 'Other efforts recorded on this matched route, fastest first.',
                    'effort_key' => null,
                    'effort_label' => null,
                    'items' => $mappedRoute,
                ];
            }
        }

        // 3. Similar Pace & Distance runs (great for comparing HR / efficiency at comparable pace)
        if ($baseline->distance_meters >= 500.0 && $baseline->avg_speed !== null && $baseline->avg_speed > 0.0) {
            $lowDist = $baseline->distance_meters * (1.0 - self::SUGGESTION_DISTANCE_RATIO);
            $highDist = $baseline->distance_meters * (1.0 + self::SUGGESTION_DISTANCE_RATIO);
            $baseSpeed = $baseline->avg_speed;
            $baseHr = $baseline->avg_hr;

            $similarActivities = array_values(
                $this->baseCandidateQuery()
                    ->where('activities.sport_category', $baselineSport)
                    ->whereNotIn('activities.id', $selectedIds)
                    ->whereBetween('activities.distance_meters', [$lowDist, $highDist])
                    ->whereNotNull('activities.avg_speed')
                    ->where('activities.avg_speed', '>', 0)
                    ->orderByRaw('ABS(activities.avg_speed - ?) ASC', [$baseSpeed])
                    ->orderByDesc('activities.started_at_local')
                    ->limit(6)
                    ->get()
                    ->all(),
            );

            if ($similarActivities !== []) {
                $mappedSimilar = $this->mapActivities(
                    $similarActivities,
                    null,
                    false,
                    [],
                    static function (Activity $act) use ($baseHr): string {
                        if ($baseHr !== null && $act->avg_hr !== null) {
                            $diff = $act->avg_hr - $baseHr;

                            if ($diff === 0) {
                                return 'Same HR';
                            }

                            return sprintf('%+d bpm', $diff);
                        }

                        return 'Similar Pace';
                    },
                );

                $groups[] = [
                    'key' => 'similar_pace',
                    'title' => 'Similar Pace & Distance',
                    'subtitle' => 'Closest average pace within ±20% distance — compare heart rate and conditions at equivalent effort.',
                    'effort_key' => null,
                    'effort_label' => null,
                    'items' => $mappedSimilar,
                ];
            }
        }

        // 4. Recent Same-Sport Sessions
        $recent = $this->recentCandidates($selectedIds, $baselineSport, 6);

        if ($recent !== []) {
            $sportLabel = $this->sportLabel($baselineSport);
            $groups[] = [
                'key' => 'recent',
                'title' => "Recent {$sportLabel} Sessions",
                'subtitle' => 'Most recent sessions in this sport.',
                'effort_key' => null,
                'effort_label' => null,
                'items' => $recent,
            ];
        }

        return $groups;
    }

    /**
     * @return Builder<Activity>
     */
    private function baseCandidateQuery(): Builder
    {
        return Activity::query()
            ->select([
                'activities.id',
                'activities.name',
                'activities.started_at_local',
                'activities.sport_category',
                'activities.sport_discipline',
                'activities.discipline_override',
                'activities.is_indoor',
                'activities.location_name',
                'activities.distance_meters',
                'activities.duration_seconds',
                'activities.avg_speed',
                'activities.avg_hr',
                'activities.elevation_gain',
                'activities.avg_power',
                'activities.is_favorite',
                'activities.is_pr',
                'activities.streams_synced_at',
            ])
            ->withExists([
                'stream as stream_exists' => static function (Builder $streamQuery): void {
                    $streamQuery
                        ->whereNotNull('series')
                        ->where('series', '!=', '[]');
                },
            ]);
    }

    /**
     * Case-insensitive search across name, location, and date that handles both ASCII and accented UTF-8.
     *
     * @param  Builder<Activity>  $query
     */
    private function applyUnicodeSearch(Builder $query, string $search): void
    {
        $variants = array_values(array_unique([
            $search,
            mb_strtolower($search, 'UTF-8'),
            mb_convert_case($search, MB_CASE_TITLE, 'UTF-8'),
            mb_strtoupper($search, 'UTF-8'),
        ]));

        $patterns = array_map(
            static fn (string $term): string => '%'.str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $term).'%',
            $variants,
        );

        $query->where(function (Builder $sub) use ($patterns): void {
            foreach ($patterns as $pattern) {
                $sub->orWhereRaw("activities.name LIKE ? ESCAPE '\\'", [$pattern])
                    ->orWhereRaw("COALESCE(activities.location_name, '') LIKE ? ESCAPE '\\'", [$pattern]);
            }

            $sub->orWhereRaw("activities.started_at_local LIKE ? ESCAPE '\\'", [$patterns[0]]);
        });
    }

    /**
     * @param  Builder<Activity>  $query
     */
    private function applySportFilter(Builder $query, string $sport): void
    {
        if (in_array($sport, ['running', 'biking', 'walking', 'hiking', 'swimming', 'cardio', 'other'], true)) {
            $query->where('activities.sport_category', $sport);

            return;
        }

        $this->sports->applyScope($query, $sport);
    }

    /**
     * Determine which Endurance PR board key applies to the current candidate filter.
     * Returns null when the user explicitly asked for 'all' sports (no single PR board).
     */
    private function resolveBoardKeyForFilter(?string $rawSport, ?Activity $baseline): ?string
    {
        if ($rawSport === 'all') {
            return null;
        }

        if ($rawSport !== null) {
            if ($rawSport === 'running' && $baseline !== null && $baseline->sport_category === 'running') {
                return $this->resolveBoardKeyForActivity($baseline);
            }

            return $rawSport === 'biking' ? 'cycling' : $rawSport;
        }

        return $baseline !== null ? $this->resolveBoardKeyForActivity($baseline) : null;
    }

    /**
     * Build a SQLite window-function subquery selecting the single canonical BestEffort row per activity
     * and its all-time rank for `$distanceKey`, matching `SportRegistry::applyBestEffortScope()` and
     * `SportRegistry::deduplicateBestEfforts()` identically.
     *
     * @param  list<string>|null  $effortSports
     */
    private function buildCanonicalRankedEffortsSubquery(
        string $distanceKey,
        ?string $boardKey,
        ?array $effortSports,
    ): QueryBuilder {
        $deduped = $this->buildCanonicalEffortsPerActivitySubquery($distanceKey, $boardKey, $effortSports);

        $rankExpr = $boardKey !== null
            ? 'ROW_NUMBER() OVER (ORDER BY effort_effective_seconds ASC, effort_id ASC) AS effort_rank'
            : 'NULL AS effort_rank';

        return DB::query()
            ->fromSub($deduped, 'canonical_be')
            ->selectRaw("activity_id, effort_id, distance_key, effort_effective_seconds, effort_avg_hr, {$rankExpr}")
            ->where('rn', 1);
    }

    /**
     * Build a SQLite subquery yielding the activity IDs holding any all-time Top 3 canonical best effort
     * on the active board, without hydrating Eloquent models into PHP.
     *
     * @param  list<string>  $effortSports
     */
    private function buildTopThreeEffortActivityIdsSubquery(string $boardKey, array $effortSports): QueryBuilder
    {
        $deduped = $this->buildCanonicalEffortsPerActivitySubquery(null, $boardKey, $effortSports);

        $ranked = DB::query()
            ->fromSub($deduped, 'canonical_be')
            ->selectRaw('activity_id, ROW_NUMBER() OVER (PARTITION BY distance_key ORDER BY effort_effective_seconds ASC, effort_id ASC) AS dist_rank')
            ->where('rn', 1);

        return DB::query()
            ->fromSub($ranked, 'ranked_be')
            ->select('activity_id')
            ->where('dist_rank', '<=', 3);
    }

    /**
     * Build the inner `ROW_NUMBER()` subquery that picks the canonical BestEffort per `(activity_id, distance_key)`
     * using the exact same preference order as `SportRegistry::compareDuplicateBestEfforts()`.
     *
     * @param  list<string>|null  $effortSports
     */
    private function buildCanonicalEffortsPerActivitySubquery(
        ?string $distanceKey,
        ?string $boardKey,
        ?array $effortSports,
    ): QueryBuilder {
        $normalizedBoardKey = $boardKey !== null ? $this->sports->normalizeKey($boardKey) : null;
        $trailInRunningPrs = (bool) $this->sports->resolvedConfig()['best_efforts']['trail_in_running_prs'];

        // Canonical sport expression mirroring SportRegistry::resolveBestEffortSport()
        if ($normalizedBoardKey === 'trail_running') {
            $canonicalMatchSql = "CASE WHEN best_efforts.sport = 'trail_running' THEN 0 ELSE 1 END";
        } else {
            $runningCanonicalSql = $trailInRunningPrs
                ? "'running'"
                : "CASE WHEN COALESCE(activities.discipline_override, activities.sport_discipline) = 'trail' THEN 'trail_running' ELSE 'running' END";

            $canonicalSportSql = "CASE
                WHEN activities.sport_category = 'running' THEN {$runningCanonicalSql}
                WHEN activities.sport_category = 'biking' THEN CASE COALESCE(activities.discipline_override, activities.sport_discipline, 'other')
                    WHEN 'road' THEN 'road_biking'
                    WHEN 'gravel' THEN 'gravel_cycling'
                    WHEN 'mtb' THEN 'mtb_cycling'
                    WHEN 'ebike' THEN 'ebike_cycling'
                    ELSE NULL END
                ELSE NULL END";

            $canonicalMatchSql = "CASE WHEN best_efforts.sport = ({$canonicalSportSql}) THEN 0 ELSE 1 END";
        }

        $bindings = [];
        $sportList = $effortSports !== null ? array_slice($effortSports, 0, 6) : [];
        $preferredOrderSql = match (count($sportList)) {
            1 => 'CASE best_efforts.sport WHEN ? THEN 0 ELSE 999 END',
            2 => 'CASE best_efforts.sport WHEN ? THEN 0 WHEN ? THEN 1 ELSE 999 END',
            3 => 'CASE best_efforts.sport WHEN ? THEN 0 WHEN ? THEN 1 WHEN ? THEN 2 ELSE 999 END',
            4 => 'CASE best_efforts.sport WHEN ? THEN 0 WHEN ? THEN 1 WHEN ? THEN 2 WHEN ? THEN 3 ELSE 999 END',
            5 => 'CASE best_efforts.sport WHEN ? THEN 0 WHEN ? THEN 1 WHEN ? THEN 2 WHEN ? THEN 3 WHEN ? THEN 4 ELSE 999 END',
            6 => 'CASE best_efforts.sport WHEN ? THEN 0 WHEN ? THEN 1 WHEN ? THEN 2 WHEN ? THEN 3 WHEN ? THEN 4 WHEN ? THEN 5 ELSE 999 END',
            default => '0',
        };
        $bindings = $sportList;

        $effectiveSecondsSql = 'COALESCE(best_efforts.override_seconds, best_efforts.elapsed_seconds)';
        $rowNumberSql = "ROW_NUMBER() OVER (
            PARTITION BY best_efforts.activity_id, best_efforts.distance_key
            ORDER BY
                {$canonicalMatchSql} ASC,
                {$preferredOrderSql} ASC,
                CASE WHEN {$effectiveSecondsSql} > 0 THEN 0 ELSE 1 END ASC,
                {$effectiveSecondsSql} ASC,
                best_efforts.id ASC
        ) AS rn";

        $scopedActivities = Activity::query()->select('activities.id');

        if ($boardKey !== null) {
            $this->sports->applyBestEffortScope($scopedActivities, $boardKey);
        }

        $inner = DB::table('best_efforts')
            ->join('activities', 'activities.id', '=', 'best_efforts.activity_id')
            ->whereNull('activities.excluded_at')
            ->where('best_efforts.is_excluded', false)
            ->whereIn('activities.id', $scopedActivities->toBase())
            ->selectRaw(
                "best_efforts.activity_id, best_efforts.id AS effort_id, best_efforts.distance_key, {$effectiveSecondsSql} AS effort_effective_seconds, best_efforts.avg_hr AS effort_avg_hr, {$rowNumberSql}",
                $bindings,
            );

        if ($distanceKey !== null) {
            $inner->where('best_efforts.distance_key', $distanceKey);
        }

        if ($effortSports !== null && $effortSports !== []) {
            $inner->whereIn('best_efforts.sport', $effortSports);
        }

        return $inner;
    }

    /**
     * @return list<int>
     */
    private function queryAvailableYears(?string $sport): array
    {
        $yearQuery = Activity::query();

        if ($sport !== null && $sport !== 'all') {
            $this->applySportFilter($yearQuery, $sport);
        }

        return array_values(
            $yearQuery
                ->selectRaw('DISTINCT CAST(substr(started_at_local, 1, 4) AS INTEGER) AS year')
                ->orderByDesc('year')
                ->pluck('year')
                ->filter(static fn (mixed $yr): bool => is_numeric($yr) && (int) $yr >= 1990)
                ->map(static fn (mixed $yr): int => (int) $yr)
                ->all(),
        );
    }

    /**
     * @return list<CandidateEffortOption>
     */
    private function queryAvailableEfforts(?string $boardKey): array
    {
        $effortSports = null;

        if ($boardKey !== null) {
            $effortSports = $this->sports->bestEffortSportsFor($boardKey);

            if ($effortSports === []) {
                return [];
            }
        }

        $scopedActivities = Activity::query()->select('activities.id');

        if ($boardKey !== null) {
            $this->sports->applyBestEffortScope($scopedActivities, $boardKey);
        }

        $effortRows = BestEffort::query()
            ->selectRaw('distance_key, MAX(distance_meters) AS distance_meters, COUNT(DISTINCT activity_id) AS activity_count')
            ->where('is_excluded', false)
            ->whereIn('activity_id', $scopedActivities->toBase())
            ->when($effortSports !== null, fn (Builder $q): Builder => $q->whereIn('sport', $effortSports))
            ->groupBy('distance_key')
            ->orderBy('distance_meters')
            ->get();

        $availableEfforts = [];

        foreach ($effortRows as $row) {
            $key = (string) $row->distance_key;
            $availableEfforts[] = [
                'key' => $key,
                'label' => self::distanceLabel($key),
                'distance_meters' => (float) $row->getAttribute('distance_meters'),
                'count' => (int) $row->getAttribute('activity_count'),
            ];
        }

        return $availableEfforts;
    }

    /**
     * @param  list<int>  $excludeIds
     */
    private function countRouteAttempts(?int $routeClusterId, array $excludeIds): int
    {
        if ($routeClusterId === null) {
            return 0;
        }

        $query = Activity::query()
            ->whereHas('routeFingerprint', static function (Builder $q) use ($routeClusterId): void {
                $q->where('route_cluster_id', $routeClusterId)
                    ->where('is_unlinked', false);
            });

        if ($excludeIds !== []) {
            $query->whereNotIn('activities.id', $excludeIds);
        }

        return $query->count();
    }

    /**
     * @param  Builder<Activity>  $query
     */
    private function applySort(Builder $query, string $sort, ?string $effortKey, ?Activity $baseline): void
    {
        if ($sort === 'effort_fastest' && $effortKey !== null) {
            $query->orderBy('matched_be.effort_effective_seconds')
                ->orderByDesc('activities.started_at_local')
                ->orderByDesc('activities.id');

            return;
        }

        if ($sort === 'effort_hr_asc' && $effortKey !== null) {
            $query->orderByRaw('CASE WHEN matched_be.effort_avg_hr IS NULL THEN 1 ELSE 0 END ASC')
                ->orderBy('matched_be.effort_avg_hr')
                ->orderBy('matched_be.effort_effective_seconds')
                ->orderByDesc('activities.id');

            return;
        }

        if ($sort === 'fastest') {
            $query->orderByRaw('CASE WHEN activities.avg_speed IS NULL OR activities.avg_speed <= 0 THEN 1 ELSE 0 END ASC')
                ->orderByDesc('activities.avg_speed')
                ->orderByDesc('activities.started_at_local')
                ->orderByDesc('activities.id');

            return;
        }

        if ($sort === 'hr_asc') {
            $query->orderByRaw('CASE WHEN activities.avg_hr IS NULL THEN 1 ELSE 0 END ASC')
                ->orderBy('activities.avg_hr')
                ->orderByDesc('activities.started_at_local')
                ->orderByDesc('activities.id');

            return;
        }

        if ($sort === 'hr_desc') {
            $query->orderByRaw('CASE WHEN activities.avg_hr IS NULL THEN 1 ELSE 0 END ASC')
                ->orderByDesc('activities.avg_hr')
                ->orderByDesc('activities.started_at_local')
                ->orderByDesc('activities.id');

            return;
        }

        if ($sort === 'distance_desc') {
            $query->orderByDesc('activities.distance_meters')
                ->orderByDesc('activities.started_at_local')
                ->orderByDesc('activities.id');

            return;
        }

        if ($sort === 'distance_asc') {
            $query->orderBy('activities.distance_meters')
                ->orderByDesc('activities.started_at_local')
                ->orderByDesc('activities.id');

            return;
        }

        if ($sort === 'closest_distance' && $baseline !== null && $baseline->distance_meters > 0.0) {
            $query->orderByRaw('ABS(activities.distance_meters - ?) ASC', [$baseline->distance_meters])
                ->orderByDesc('activities.started_at_local')
                ->orderByDesc('activities.id');

            return;
        }

        if ($sort === 'closest_pace' && $baseline !== null && $baseline->avg_speed !== null && $baseline->avg_speed > 0.0) {
            $query->orderByRaw('CASE WHEN activities.avg_speed IS NULL OR activities.avg_speed <= 0 THEN 1 ELSE 0 END ASC')
                ->orderByRaw('ABS(activities.avg_speed - ?) ASC', [$baseline->avg_speed])
                ->orderByDesc('activities.started_at_local')
                ->orderByDesc('activities.id');

            return;
        }

        $query->orderByDesc('activities.started_at_local')
            ->orderByDesc('activities.id');
    }

    /**
     * @param  list<Activity>  $activities
     * @return array<int, true>
     */
    private function resolveSameRouteActivityIds(array $activities, ?int $baselineRouteClusterId): array
    {
        if ($baselineRouteClusterId === null || $activities === []) {
            return [];
        }

        $ids = array_map(static fn (Activity $a): int => $a->id, $activities);

        $matched = DB::table('activity_route_fingerprints')
            ->whereIn('activity_id', $ids)
            ->where('route_cluster_id', $baselineRouteClusterId)
            ->where('is_unlinked', false)
            ->pluck('activity_id')
            ->map(static fn (mixed $id): int => (int) $id)
            ->all();

        return array_fill_keys($matched, true);
    }

    /**
     * @param  list<Activity>  $activities
     * @param  array<int, true>  $sameRouteIds
     * @param  (callable(Activity, ?MatchedEffortSummary): ?string)|null  $tagResolver
     * @return list<ComparisonCandidate>
     */
    private function mapActivities(
        array $activities,
        ?string $effortKey = null,
        bool $includeRank = false,
        array $sameRouteIds = [],
        ?callable $tagResolver = null,
    ): array {
        $label = $effortKey !== null ? self::distanceLabel($effortKey) : null;
        $result = [];

        foreach ($activities as $activity) {
            $matchedEffort = null;
            $rawEffSeconds = $activity->getAttribute('effort_effective_seconds');

            if ($effortKey !== null && $label !== null && is_numeric($rawEffSeconds)) {
                $rawEffHr = $activity->getAttribute('effort_avg_hr');
                $rawRank = $activity->getAttribute('effort_rank');

                $matchedEffort = [
                    'distance_key' => $effortKey,
                    'label' => $label,
                    'effective_seconds' => round((float) $rawEffSeconds, 2),
                    'avg_hr' => is_numeric($rawEffHr) ? (int) $rawEffHr : null,
                    'rank' => ($includeRank && is_numeric($rawRank)) ? (int) $rawRank : null,
                ];
            }

            $result[] = [
                'id' => $activity->id,
                'name' => $activity->name,
                'started_at_local' => $activity->started_at_local->format('Y-m-d H:i:s'),
                'sport_category' => $activity->sport_category,
                'effective_discipline' => $activity->effectiveDiscipline(),
                'is_indoor' => $activity->is_indoor,
                'location_name' => $activity->location_name,
                'distance_meters' => $activity->distance_meters,
                'duration_seconds' => $activity->duration_seconds,
                'avg_speed' => $activity->avg_speed,
                'avg_hr' => $activity->avg_hr,
                'has_streams' => (bool) $activity->getAttribute('stream_exists'),
                'is_favorite' => $activity->is_favorite,
                'is_pr' => $activity->is_pr,
                'elevation_gain' => $activity->elevation_gain,
                'avg_power' => $activity->avg_power,
                'matched_effort' => $matchedEffort,
                'same_route' => isset($sameRouteIds[$activity->id]),
                'suggestion_tag' => $tagResolver !== null ? $tagResolver($activity, $matchedEffort) : null,
            ];
        }

        return $result;
    }
}

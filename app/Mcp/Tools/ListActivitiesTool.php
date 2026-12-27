<?php

namespace App\Mcp\Tools;

use App\Mcp\Concerns\ChecksMcpEnabled;
use App\Models\Activity;
use App\Services\Mcp\McpTelemetryHelper;
use App\Support\SportRegistry;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Validation\Rule;
use InvalidArgumentException;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;
use Laravel\Mcp\Server\Tools\Annotations\IsIdempotent;
use Laravel\Mcp\Server\Tools\Annotations\IsOpenWorld;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Name('list-activities')]
#[Description('List compact non-excluded activities in canonical metric units with filters (sport, discipline, date range, search, PR, favorite, indoor, min/max distance) and pagination (limit 1–50). Never returns raw stream series.')]
#[IsReadOnly(true)]
#[IsIdempotent(true)]
#[IsOpenWorld(false)]
#[IsDestructive(false)]
class ListActivitiesTool extends Tool
{
    use ChecksMcpEnabled;

    /** @var list<string> */
    private const array VALID_SORTS = ['date', 'distance', 'duration', 'elevation', 'hr', 'load'];

    public function __construct(
        private readonly SportRegistry $sports,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'sport' => $schema->string()->description('Optional sport filter (e.g. running, road_running, cycling, all).'),
            'discipline' => $schema->string()->description('Optional effective discipline filter (e.g. road, trail, track, gravel, mtb).'),
            'from' => $schema->string()->description('Optional start date (YYYY-MM-DD).'),
            'to' => $schema->string()->description('Optional end date (YYYY-MM-DD).'),
            'search' => $schema->string()->description('Optional case-insensitive substring search across activity name and location.'),
            'is_pr' => $schema->boolean()->description('Filter to PR activities when true.'),
            'is_favorite' => $schema->boolean()->description('Filter to favorite activities when true.'),
            'is_indoor' => $schema->boolean()->description('Filter by indoor (true) or outdoor (false).'),
            'min_distance_km' => $schema->number()->min(0)->description('Minimum activity distance in km.'),
            'max_distance_km' => $schema->number()->min(0)->description('Maximum activity distance in km.'),
            'sort' => $schema->string()->enum(self::VALID_SORTS)->description('Sort column (default: date).'),
            'dir' => $schema->string()->enum(['asc', 'desc'])->description('Sort direction (default: desc).'),
            'limit' => $schema->integer()->min(1)->max(50)->description('Max rows to return (1–50, default 20).'),
            'offset' => $schema->integer()->min(0)->description('Pagination offset (default 0).'),
        ];
    }

    public function handle(Request $request): Response|ResponseFactory
    {
        $emptyToNull = [];

        foreach (['sport', 'discipline', 'from', 'to', 'search', 'sort', 'dir'] as $field) {
            $value = $request->get($field);

            if (is_string($value) && trim($value) === '') {
                $emptyToNull[$field] = null;
            }
        }

        if ($emptyToNull !== []) {
            $request->merge($emptyToNull);
        }

        $validated = $request->validate([
            'sport' => ['nullable', 'string', 'max:64'],
            'discipline' => ['nullable', 'string', 'max:64'],
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:from'],
            'search' => ['nullable', 'string', 'max:120'],
            'is_pr' => ['nullable', 'boolean'],
            'is_favorite' => ['nullable', 'boolean'],
            'is_indoor' => ['nullable', 'boolean'],
            'min_distance_km' => ['nullable', 'numeric', 'min:0'],
            'max_distance_km' => ['nullable', 'numeric', 'min:0'],
            'sort' => ['nullable', 'string', Rule::in(self::VALID_SORTS)],
            'dir' => ['nullable', 'string', Rule::in(['asc', 'desc'])],
            'limit' => ['nullable', 'integer', 'min:1', 'max:50'],
            'offset' => ['nullable', 'integer', 'min:0'],
        ]);

        $query = Activity::query();

        try {
            $rawSport = is_string($validated['sport'] ?? null) ? $validated['sport'] : null;
            $normalizedSport = McpTelemetryHelper::resolveSportFilter($rawSport, $this->sports);
        } catch (InvalidArgumentException $e) {
            return Response::error($e->getMessage());
        }

        if ($normalizedSport !== 'all') {
            $this->sports->applyScope($query, $normalizedSport);
        }

        if (is_string($validated['discipline'] ?? null) && trim($validated['discipline']) !== '') {
            $query->whereRaw('COALESCE(discipline_override, sport_discipline) = ?', [
                strtolower(trim($validated['discipline'])),
            ]);
        }

        if (is_string($validated['from'] ?? null)) {
            $query->where('started_at_local', '>=', $validated['from'].' 00:00:00');
        }

        if (is_string($validated['to'] ?? null)) {
            $query->where('started_at_local', '<=', $validated['to'].' 23:59:59');
        }

        if (is_string($validated['search'] ?? null) && trim($validated['search']) !== '') {
            $escaped = str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], mb_strtolower(trim($validated['search'])));
            $pattern = '%'.$escaped.'%';

            $query->where(function (Builder $sub) use ($pattern): void {
                $sub->whereRaw("LOWER(name) LIKE ? ESCAPE '\\'", [$pattern])
                    ->orWhereRaw("LOWER(COALESCE(location_name, '')) LIKE ? ESCAPE '\\'", [$pattern]);
            });
        }

        if (array_key_exists('is_pr', $validated) && $validated['is_pr'] !== null) {
            $query->where('is_pr', (bool) $validated['is_pr']);
        }

        if (array_key_exists('is_favorite', $validated) && $validated['is_favorite'] !== null) {
            $query->where('is_favorite', (bool) $validated['is_favorite']);
        }

        if (array_key_exists('is_indoor', $validated) && $validated['is_indoor'] !== null) {
            $query->where('is_indoor', (bool) $validated['is_indoor']);
        }

        if (isset($validated['min_distance_km'])) {
            $query->where('distance_meters', '>=', ((float) $validated['min_distance_km']) * 1000.0);
        }

        if (isset($validated['max_distance_km'])) {
            $query->where('distance_meters', '<=', ((float) $validated['max_distance_km']) * 1000.0);
        }

        $total = (clone $query)->count();

        $sort = is_string($validated['sort'] ?? null) ? $validated['sort'] : 'date';
        $dir = is_string($validated['dir'] ?? null) && $validated['dir'] === 'asc' ? 'asc' : 'desc';
        $limit = isset($validated['limit']) ? (int) $validated['limit'] : 20;
        $offset = isset($validated['offset']) ? (int) $validated['offset'] : 0;

        if ($sort === 'load') {
            $loadOrderExpression = 'COALESCE(NULLIF(tss, 0), NULLIF(training_load, 0))';
            $query->orderByRaw("CASE WHEN {$loadOrderExpression} IS NULL THEN 1 ELSE 0 END ASC")
                ->orderByRaw("{$loadOrderExpression} {$dir}");
        } else {
            $sortColumn = match ($sort) {
                'distance' => 'distance_meters',
                'duration' => 'duration_seconds',
                'elevation' => 'elevation_gain',
                'hr' => 'avg_hr',
                default => 'started_at_local',
            };

            if ($sortColumn !== 'started_at_local') {
                $query->orderByRaw("CASE WHEN {$sortColumn} IS NULL THEN 1 ELSE 0 END ASC");
            }

            $query->orderBy($sortColumn, $dir);
        }

        $activities = $query
            ->select([
                'id',
                'name',
                'sport_category',
                'sport_discipline',
                'discipline_override',
                'is_indoor',
                'started_at_local',
                'location_name',
                'distance_meters',
                'duration_seconds',
                'moving_duration_seconds',
                'elevation_gain',
                'avg_speed',
                'avg_hr',
                'max_hr',
                'avg_cadence',
                'avg_power',
                'normalized_power',
                'tss',
                'training_load',
                'calories',
                'execution_score',
                'workout_feel',
                'workout_rpe',
                'hr_zone_1_seconds',
                'hr_zone_2_seconds',
                'hr_zone_3_seconds',
                'hr_zone_4_seconds',
                'hr_zone_5_seconds',
                'is_pr',
                'is_favorite',
                'streams_synced_at',
            ])
            ->with('derivedMetrics:id,activity_id,efficiency_factor,decoupling_pct,decoupling_metric,pacing_strategy,split_ratio,pace_cv_pct')
            ->withExists('stream')
            ->orderBy('id', $dir)
            ->offset($offset)
            ->limit($limit)
            ->get();

        $items = [];

        foreach ($activities as $activity) {
            $speedKmh = ($activity->avg_speed !== null && $activity->avg_speed > 0.0)
                ? round($activity->avg_speed * 3.6, 2)
                : null;
            $paceSecPerKm = ($activity->avg_speed !== null && $activity->avg_speed > 0.0)
                ? round(1000.0 / $activity->avg_speed, 1)
                : null;

            $z1 = max(0.0, (float) ($activity->hr_zone_1_seconds ?? 0.0));
            $z2 = max(0.0, (float) ($activity->hr_zone_2_seconds ?? 0.0));
            $z3 = max(0.0, (float) ($activity->hr_zone_3_seconds ?? 0.0));
            $z4 = max(0.0, (float) ($activity->hr_zone_4_seconds ?? 0.0));
            $z5 = max(0.0, (float) ($activity->hr_zone_5_seconds ?? 0.0));
            $totalHrZoneSec = $z1 + $z2 + $z3 + $z4 + $z5;
            $lowHrPct = $totalHrZoneSec > 0.0 ? round((($z1 + $z2) / $totalHrZoneSec) * 100.0, 1) : null;

            $items[] = [
                'id' => $activity->id,
                'name' => $activity->name,
                'sport_key' => $this->sports->resolveActivitySportKey($activity),
                'sport_category' => $activity->sport_category,
                'effective_discipline' => $activity->effectiveDiscipline(),
                'is_indoor' => $activity->is_indoor,
                'started_at_local' => $activity->started_at_local->format('Y-m-d H:i:s'),
                'location_name' => $activity->location_name,
                'distance_km' => round($activity->distance_meters / 1000.0, 2),
                'duration_seconds' => round($activity->duration_seconds, 1),
                'moving_duration_seconds' => $activity->moving_duration_seconds !== null ? round($activity->moving_duration_seconds, 1) : null,
                'elevation_gain_m' => $activity->elevation_gain !== null ? round($activity->elevation_gain, 1) : null,
                'avg_speed_kmh' => $speedKmh,
                'avg_pace_sec_per_km' => $paceSecPerKm,
                'avg_hr' => $activity->avg_hr,
                'max_hr' => $activity->max_hr,
                'avg_cadence' => $activity->avg_cadence !== null ? round($activity->avg_cadence, 1) : null,
                'avg_power_w' => $activity->avg_power !== null ? round($activity->avg_power, 1) : null,
                'normalized_power_w' => $activity->normalized_power !== null ? round($activity->normalized_power, 1) : null,
                'tss' => $activity->tss !== null ? round($activity->tss, 1) : null,
                'training_load' => $activity->training_load !== null ? round($activity->training_load, 1) : null,
                'calories' => $activity->calories,
                'execution_score' => $activity->execution_score,
                'workout_feel' => $activity->workout_feel,
                'workout_rpe' => $activity->workout_rpe,
                'low_hr_pct' => $lowHrPct,
                'efficiency_factor' => $activity->derivedMetrics?->efficiency_factor,
                'ef_basis' => McpTelemetryHelper::efBasis($activity->derivedMetrics?->decoupling_metric),
                'decoupling_pct' => $activity->derivedMetrics?->decoupling_pct,
                'pacing_strategy' => $activity->derivedMetrics?->pacing_strategy,
                'split_ratio' => $activity->derivedMetrics?->split_ratio,
                'pace_cv_pct' => $activity->derivedMetrics?->pace_cv_pct,
                'is_pr' => $activity->is_pr,
                'is_favorite' => $activity->is_favorite,
                'has_stream' => $activity->streams_synced_at !== null || (bool) $activity->getAttribute('stream_exists'),
            ];
        }

        return Response::structured([
            'units' => 'metric',
            'total' => $total,
            'limit' => $limit,
            'offset' => $offset,
            'has_more' => ($offset + count($items)) < $total,
            'activities' => $items,
        ]);
    }
}

<?php

namespace App\Mcp\Tools;

use App\Mcp\Concerns\ChecksMcpEnabled;
use App\Models\BestEffort;
use App\Services\Mcp\McpTelemetryHelper;
use App\Support\SportRegistry;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Database\Eloquent\Builder;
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

#[Name('list-best-efforts')]
#[Description('List personal best efforts as one leaderboard per sport (running, plus trail_running when trail PRs are tracked separately, plus cycling for the enabled cycling PR disciplines), following the user\'s Splitline best-effort settings. Without distance_key each board holds the current record per distance; with distance_key each board ranks attempts at that distance. Includes source, has_override, pace (sec/km) and speed (km/h). Excluded activities are always omitted.')]
#[IsReadOnly(true)]
#[IsIdempotent(true)]
#[IsOpenWorld(false)]
#[IsDestructive(false)]
class ListBestEffortsTool extends Tool
{
    use ChecksMcpEnabled;

    public function __construct(
        private readonly SportRegistry $sports,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'sport' => $schema->string()
                ->description('Optional sport key to return a single board (e.g. running, road_running, trail_running, track_running, cycling, road_cycling, gravel_cycling, mtb_cycling). Omit for every board.'),
            'distance_key' => $schema->string()
                ->description('Optional distance key (e.g. 400m, 1k, 1mi, 5k, 10k, half_marathon, marathon, 40k, 100k). When provided, each board ranks attempts at that distance.'),
            'include_excluded' => $schema->boolean()
                ->description('Include best-effort rows manually marked is_excluded=true (default false). Excluded activities remain hidden.'),
            'limit' => $schema->integer()
                ->min(1)
                ->max(100)
                ->description('Maximum rows per board (1–100, default 50).'),
        ];
    }

    public function handle(Request $request): Response|ResponseFactory
    {
        $validated = $request->validate([
            'sport' => ['nullable', 'string', 'max:64'],
            'distance_key' => ['nullable', 'string', 'max:64'],
            'include_excluded' => ['nullable', 'boolean'],
            'limit' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        $rawSport = is_string($validated['sport'] ?? null) && trim($validated['sport']) !== ''
            ? trim($validated['sport'])
            : null;
        $boardKeys = $rawSport !== null ? [$rawSport] : McpTelemetryHelper::bestEffortBoardKeys($this->sports);

        $selections = [];

        try {
            foreach ($boardKeys as $boardKey) {
                $selection = McpTelemetryHelper::resolveBestEffortSelection($boardKey, $this->sports);
                $selections[$selection['sport_key']] = $selection;
            }
        } catch (InvalidArgumentException $e) {
            return Response::error($e->getMessage());
        }

        $distanceKey = is_string($validated['distance_key'] ?? null) && trim($validated['distance_key']) !== ''
            ? strtolower(trim($validated['distance_key']))
            : null;
        $includeExcluded = (bool) ($validated['include_excluded'] ?? false);
        $limit = isset($validated['limit']) ? (int) $validated['limit'] : 50;

        $boards = [];
        $totalCount = 0;

        foreach ($selections as $sportKey => $selection) {
            $efforts = $this->rankedEfforts($sportKey, $selection['best_effort_sports'], $distanceKey, $includeExcluded);

            if ($distanceKey === null) {
                $efforts = $this->currentRecordsPerDistance($efforts);
            }

            $items = [];

            foreach (array_slice($efforts, 0, $limit) as $index => $effort) {
                $items[] = $this->formatEffort($effort, $distanceKey !== null ? $index + 1 : 1);
            }

            $boards[$sportKey] = [
                'best_effort_sports' => $selection['best_effort_sports'],
                'count' => count($items),
                'total' => count($efforts),
                'efforts' => $items,
            ];
            $totalCount += count($items);
        }

        return Response::structured([
            'units' => 'metric',
            'mode' => $distanceKey !== null ? 'ranked_efforts_for_distance' : 'current_records',
            'filters' => [
                'sport' => $rawSport,
                'distance_key' => $distanceKey,
                'include_excluded' => $includeExcluded,
            ],
            'count' => $totalCount,
            'boards' => $boards,
        ]);
    }

    /**
     * Efforts for one board, fastest first.
     *
     * @param  list<string>  $bestEffortSports
     * @return list<BestEffort>
     */
    private function rankedEfforts(string $sportKey, array $bestEffortSports, ?string $distanceKey, bool $includeExcluded): array
    {
        // whereHas('activity') also enforces Activity's NotExcludedScope.
        $query = BestEffort::query()
            ->whereIn('sport', $bestEffortSports)
            ->whereHas('activity', function (Builder $activityQuery) use ($sportKey): void {
                $this->sports->applyBestEffortScope($activityQuery, $sportKey);
            })
            ->with('activity:id,name,started_at_local,sport_category,sport_discipline,discipline_override,is_indoor');

        if ($distanceKey !== null) {
            $query->where('distance_key', $distanceKey);
        }

        if (! $includeExcluded) {
            $query->where('is_excluded', false);
        }

        $efforts = $this->sports->deduplicateBestEfforts($query->get()->all(), $sportKey, $bestEffortSports);

        usort($efforts, static function (BestEffort $a, BestEffort $b): int {
            $cmp = $a->effectiveSeconds() <=> $b->effectiveSeconds();

            return $cmp !== 0 ? $cmp : ($a->id <=> $b->id);
        });

        return $efforts;
    }

    /**
     * Keep the fastest effort per distance, ordered by distance.
     *
     * @param  list<BestEffort>  $rankedEfforts
     * @return list<BestEffort>
     */
    private function currentRecordsPerDistance(array $rankedEfforts): array
    {
        $bestByDistance = [];

        foreach ($rankedEfforts as $effort) {
            $bestByDistance[$effort->distance_key] ??= $effort;
        }

        $records = array_values($bestByDistance);
        usort($records, static fn (BestEffort $a, BestEffort $b): int => $a->distance_meters <=> $b->distance_meters);

        return $records;
    }

    /**
     * @return array<string, mixed>
     */
    private function formatEffort(BestEffort $effort, int $rank): array
    {
        $effectiveSeconds = $effort->effectiveSeconds();
        $speedMps = $effectiveSeconds > 0.0 ? ($effort->distance_meters / $effectiveSeconds) : null;

        return [
            'rank' => $rank,
            'id' => $effort->id,
            'sport' => $effort->sport,
            'distance_key' => $effort->distance_key,
            'distance_km' => round($effort->distance_meters / 1000.0, 3),
            'distance_m' => round($effort->distance_meters, 1),
            'effective_seconds' => round($effectiveSeconds, 1),
            'elapsed_seconds' => round($effort->elapsed_seconds, 1),
            'override_seconds' => $effort->override_seconds !== null ? round($effort->override_seconds, 1) : null,
            'has_override' => $effort->override_seconds !== null,
            'source' => $effort->source,
            'is_excluded' => $effort->is_excluded,
            'pace_sec_per_km' => McpTelemetryHelper::mpsToSecPerKm($speedMps),
            'speed_kmh' => McpTelemetryHelper::mpsToKmh($speedMps),
            'avg_hr' => $effort->avg_hr,
            'elevation_delta_m' => $effort->elevation_delta !== null ? round($effort->elevation_delta, 1) : null,
            'achieved_at' => $effort->achieved_at->format('Y-m-d H:i:s'),
            'activity_id' => $effort->activity_id,
            'activity_name' => $effort->activity->name,
        ];
    }
}

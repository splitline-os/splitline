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

#[Name('get-best-effort-history')]
#[Description('Get the chronological personal-record breakthrough progression timeline for one best-effort board (a sport key such as running, trail_running or cycling) and distance_key, following the user\'s Splitline best-effort settings. Shows each new PR date, activity, time, pace/speed, and improvement delta. Excluded activities are always omitted.')]
#[IsReadOnly(true)]
#[IsIdempotent(true)]
#[IsOpenWorld(false)]
#[IsDestructive(false)]
class GetBestEffortHistoryTool extends Tool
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
                ->description('Sport key for the best-effort board (e.g. running, road_running, trail_running, track_running, cycling, road_cycling, gravel_cycling, mtb_cycling).')
                ->required(),
            'distance_key' => $schema->string()
                ->description('Distance key (e.g. 1k, 1mi, 5k, 10k, half_marathon, marathon, 40k).')
                ->required(),
            'include_excluded' => $schema->boolean()
                ->description('Include best-effort rows manually marked is_excluded=true (default false). Excluded activities remain hidden.'),
        ];
    }

    public function handle(Request $request): Response|ResponseFactory
    {
        $validated = $request->validate([
            'sport' => ['required', 'string', 'max:64'],
            'distance_key' => ['required', 'string', 'max:64'],
            'include_excluded' => ['nullable', 'boolean'],
        ]);

        $rawSport = trim((string) $validated['sport']);

        try {
            $selection = McpTelemetryHelper::resolveBestEffortSelection($rawSport, $this->sports);
        } catch (InvalidArgumentException $e) {
            return Response::error($e->getMessage());
        }

        $sportKey = $selection['sport_key'];
        $distanceKey = strtolower(trim((string) $validated['distance_key']));
        $includeExcluded = (bool) ($validated['include_excluded'] ?? false);

        // whereHas('activity') enforces NotExcludedScope so excluded activities never enter PR history.
        $query = BestEffort::query()
            ->whereIn('sport', $selection['best_effort_sports'])
            ->whereHas('activity', function (Builder $activityQuery) use ($sportKey): void {
                $this->sports->applyBestEffortScope($activityQuery, $sportKey);
            })
            ->with('activity:id,name,started_at_local,sport_category,sport_discipline,discipline_override,is_indoor')
            ->where('distance_key', $distanceKey)
            ->orderBy('achieved_at')
            ->orderBy('id');

        if (! $includeExcluded) {
            $query->where('is_excluded', false);
        }

        $efforts = $this->sports->deduplicateBestEfforts(
            $query->get()->all(),
            $sportKey,
            $selection['best_effort_sports'],
        );

        usort($efforts, static function (BestEffort $a, BestEffort $b): int {
            $dateCmp = $a->achieved_at->getTimestamp() <=> $b->achieved_at->getTimestamp();

            return $dateCmp !== 0 ? $dateCmp : ($a->id <=> $b->id);
        });

        $progression = [];
        $bestSoFar = null;

        foreach ($efforts as $effort) {
            $seconds = $effort->effectiveSeconds();

            if ($seconds <= 0.0) {
                continue;
            }

            if ($bestSoFar !== null && $seconds >= $bestSoFar) {
                continue;
            }

            $improvementSeconds = $bestSoFar !== null ? round($seconds - $bestSoFar, 1) : null;
            $improvementPct = ($bestSoFar !== null && $bestSoFar > 0.0)
                ? round((($seconds - $bestSoFar) / $bestSoFar) * 100.0, 2)
                : null;

            $speedMps = $effort->distance_meters / $seconds;

            $progression[] = [
                'breakthrough_number' => count($progression) + 1,
                'achieved_at' => $effort->achieved_at->format('Y-m-d H:i:s'),
                'date' => $effort->achieved_at->format('Y-m-d'),
                'sport' => $effort->sport,
                'activity_id' => $effort->activity_id,
                'activity_name' => $effort->activity->name,
                'effective_seconds' => round($seconds, 1),
                'elapsed_seconds' => round($effort->elapsed_seconds, 1),
                'has_override' => $effort->override_seconds !== null,
                'source' => $effort->source,
                'pace_sec_per_km' => McpTelemetryHelper::mpsToSecPerKm($speedMps),
                'speed_kmh' => McpTelemetryHelper::mpsToKmh($speedMps),
                'avg_hr' => $effort->avg_hr,
                'improvement_seconds' => $improvementSeconds,
                'improvement_pct' => $improvementPct,
            ];

            $bestSoFar = $seconds;
        }

        $first = $progression[0] ?? null;
        $latest = $progression !== [] ? $progression[count($progression) - 1] : null;
        $totalImprovementSeconds = ($first !== null && $latest !== null && count($progression) > 1)
            ? round($latest['effective_seconds'] - $first['effective_seconds'], 1)
            : null;

        return Response::structured([
            'units' => 'metric',
            'sport' => $sportKey,
            'best_effort_sports' => $selection['best_effort_sports'],
            'distance_key' => $distanceKey,
            'include_excluded' => $includeExcluded,
            'total_efforts_evaluated' => count($efforts),
            'breakthrough_count' => count($progression),
            'total_improvement_seconds' => $totalImprovementSeconds,
            'current_best' => $latest,
            'progression' => $progression,
        ]);
    }
}

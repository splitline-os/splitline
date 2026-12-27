<?php

namespace App\Mcp\Tools;

use App\Mcp\Concerns\ChecksMcpEnabled;
use App\Models\Segment;
use App\Services\Mcp\McpTelemetryHelper;
use App\Services\Segments\SegmentQueryService;
use Illuminate\Contracts\JsonSchema\JsonSchema;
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

#[Name('get-segment-history')]
#[Description('Inspect progression and personal leaderboard for a climb or custom segment (by segment_id from list-segments), including elapsed time, pace, VAM, W/kg, HR, cadence, and weather context. Omits polyline and raw elevation profile arrays.')]
#[IsReadOnly(true)]
#[IsIdempotent(true)]
#[IsOpenWorld(false)]
#[IsDestructive(false)]
class GetSegmentHistoryTool extends Tool
{
    use ChecksMcpEnabled;

    public function __construct(
        private readonly SegmentQueryService $segments,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'segment_id' => $schema->integer()->min(1)->description('Segment ID from list-segments.')->required(),
            'year' => $schema->integer()->min(2000)->max(2100)->description('Optional calendar year filter.'),
            'sport' => $schema->string()->description('Optional sport filter when a segment spans multiple disciplines.'),
            'limit' => $schema->integer()->min(1)->max(100)->description('Maximum efforts to return (1–100, default 50).'),
        ];
    }

    public function handle(Request $request): Response|ResponseFactory
    {
        $validated = $request->validate([
            'segment_id' => ['required', 'integer', 'min:1'],
            'year' => ['nullable', 'integer', 'min:2000', 'max:2100'],
            'sport' => ['nullable', 'string', 'max:64'],
            'limit' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        $segment = Segment::query()->find((int) $validated['segment_id']);

        if (! $segment instanceof Segment) {
            return Response::error("Segment {$validated['segment_id']} was not found.");
        }

        $year = isset($validated['year']) ? (int) $validated['year'] : null;
        $sport = is_string($validated['sport'] ?? null) && trim($validated['sport']) !== '' ? trim($validated['sport']) : null;
        $limit = isset($validated['limit']) ? (int) $validated['limit'] : 50;

        $detail = $this->segments->show($segment, $year, $sport);
        $segMeta = is_array($detail['segment'] ?? null) ? $detail['segment'] : [];
        $distM = is_numeric($segMeta['distance_meters'] ?? null) ? (float) $segMeta['distance_meters'] : 0.0;
        $rawEfforts = is_array($detail['efforts'] ?? null) ? $detail['efforts'] : [];

        $efforts = [];

        foreach (array_slice($rawEfforts, 0, $limit) as $effort) {
            if (! is_array($effort)) {
                continue;
            }

            $avgSpeed = is_numeric($effort['avg_speed'] ?? null) ? (float) $effort['avg_speed'] : null;

            $efforts[] = [
                'effort_id' => $effort['id'] ?? null,
                'activity_id' => $effort['activity_id'] ?? null,
                'activity_name' => $effort['activity_name'] ?? null,
                'date' => $effort['date'] ?? null,
                'started_at_local' => $effort['started_at_local'] ?? null,
                'sport_key' => $effort['sport_key'] ?? null,
                'rank' => $effort['display_rank'] ?? $effort['rank'] ?? null,
                'is_pr' => (bool) ($effort['is_display_pr'] ?? $effort['is_pr'] ?? false),
                'elapsed_seconds' => $effort['elapsed_seconds'] ?? null,
                'delta_pr_seconds' => $effort['delta_pr_seconds'] ?? null,
                'avg_pace_sec_per_km' => McpTelemetryHelper::mpsToSecPerKm($avgSpeed),
                'avg_speed_kmh' => McpTelemetryHelper::mpsToKmh($avgSpeed),
                'vam' => $effort['vam'] ?? null,
                'avg_hr' => $effort['avg_hr'] ?? null,
                'max_hr' => $effort['max_hr'] ?? null,
                'avg_power_w' => $effort['avg_power'] ?? null,
                'w_per_kg' => $effort['w_per_kg'] ?? null,
                'avg_cadence' => $effort['avg_cadence'] ?? null,
                'weather' => $effort['weather'] ?? null,
            ];
        }

        return Response::structured([
            'units' => 'metric',
            'segment' => [
                'segment_id' => $segMeta['id'] ?? $segment->id,
                'name' => $segMeta['name'] ?? $segment->displayName(),
                'place_label' => $segMeta['place_label'] ?? null,
                'kind' => $segMeta['kind'] ?? $segment->kind,
                'sport_key' => $segMeta['sport_key'] ?? null,
                'climb_category' => $segMeta['climb_category'] ?? null,
                'distance_km' => round($distM / 1000.0, 2),
                'elevation_gain_m' => $segMeta['elevation_gain'] ?? null,
                'avg_grade_pct' => $segMeta['avg_grade_pct'] ?? null,
                'max_grade_pct' => $segMeta['max_grade_pct'] ?? null,
                'fiets_score' => $segMeta['fiets_score'] ?? null,
                'is_starred' => (bool) ($segMeta['is_starred'] ?? false),
            ],
            'summary' => $detail['summary'] ?? null,
            'available_years' => $detail['available_years'] ?? [],
            'selected_year' => $detail['selected_year'] ?? null,
            'total_efforts' => count($rawEfforts),
            'returned_efforts' => count($efforts),
            'efforts_ranked' => $efforts,
        ]);
    }
}

<?php

namespace App\Mcp\Resources;

use App\Mcp\Concerns\ChecksMcpEnabled;
use App\Models\Activity;
use App\Services\Mcp\ActivityAnalyticsSummaryService;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\MimeType;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Contracts\HasUriTemplate;
use Laravel\Mcp\Server\Resource;
use Laravel\Mcp\Support\UriTemplate;

#[Name('activity-summary')]
#[Description('Compact single-activity analysis in canonical metric units (derived metrics, FIT telemetry, zones, splits, laps, weather, same-day health, peer comparison, route, segments, PRs, and gear) for a non-excluded activity ID.')]
#[MimeType('application/json')]
class ActivitySummaryResource extends Resource implements HasUriTemplate
{
    use ChecksMcpEnabled;

    public function __construct(
        private readonly ActivityAnalyticsSummaryService $analytics,
    ) {}

    public function uriTemplate(): UriTemplate
    {
        return new UriTemplate('splitline://activities/{activityId}');
    }

    public function handle(Request $request): Response
    {
        $rawId = $request->get('activityId');

        if (! is_scalar($rawId) || ! ctype_digit((string) $rawId) || (int) $rawId < 1) {
            return Response::error('Invalid activityId.');
        }

        // Query directly so NotExcludedScope hides excluded activities.
        $activity = Activity::query()->find((int) $rawId);

        if ($activity === null) {
            return Response::error('Activity not found.');
        }

        $payload = $this->analytics->analyze($activity);

        return Response::text(json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
    }
}

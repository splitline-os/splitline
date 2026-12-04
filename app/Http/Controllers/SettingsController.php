<?php

namespace App\Http\Controllers;

use App\Http\Requests\UpdateHealthSourcesRequest;
use App\Http\Requests\UpdateMcpSettingsRequest;
use App\Http\Requests\UpdateSegmentsSettingsRequest;
use App\Http\Requests\UpdateSportsSettingsRequest;
use App\Http\Requests\UpdateUnitsRequest;
use App\Jobs\GeocodeSegmentJob;
use App\Jobs\RefreshSubClimbFlagsJob;
use App\Models\Segment;
use App\Models\SyncRun;
use App\Services\Export\DataExportService;
use App\Services\Garmin\GarminSyncService;
use App\Services\Geocoding\NominatimClient;
use App\Services\Ingestion\AutoImportService;
use App\Services\Sync\QueueStatusService;
use App\Support\AppSettings;
use App\Support\HealthSourceRegistry;
use App\Support\MapConfig;
use App\Support\McpSettings;
use App\Support\SportRegistry;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Schema;
use Inertia\Inertia;
use JsonException;
use Splitline\Weather\OpenMeteoConfig;
use Symfony\Component\HttpFoundation\Response;

class SettingsController extends Controller
{
    public const string MCP_PENDING_TOKEN_REVEAL_SESSION_KEY = 'mcp_pending_token_reveal';

    private const int MCP_TOKEN_REVEAL_TTL_SECONDS = 60;

    public function index(
        Request $request,
        AppSettings $settings,
        SportRegistry $sports,
        QueueStatusService $queueStatus,
        HealthSourceRegistry $healthSources,
        NominatimClient $nominatim,
        MapConfig $maps,
        AutoImportService $autoImport,
        DataExportService $dataExport,
        McpSettings $mcpSettings,
    ): Response {
        $revealedToken = $this->consumePendingMcpTokenReveal($request);

        if ($revealedToken !== null) {
            Inertia::flash('mcp_new_token', $revealedToken);
        }

        $response = Inertia::render('settings/Index', [
            'unit_system' => $settings->unitSystem(),
            'timezone' => $settings->displayTimezone(),
            'provider' => [
                'name' => 'Garmin Connect',
                'configured' => GarminSyncService::isConfigured(),
            ],
            'backfill' => $this->backfillSummary(),
            'enrichment_queue' => fn (): array => $queueStatus->summary(),
            'geocoding' => [
                'enabled' => $nominatim->isEnabled(),
                'auto_sync' => (bool) config('services.nominatim.auto_sync', true),
                'host' => $nominatim->providerHost(),
                'is_public_endpoint' => $nominatim->isPublicHost(),
                'rate_limit_ms' => $nominatim->effectiveRateLimitMs(),
            ],
            'weather' => $this->weatherSettingsSummary(),
            'maps_config' => $maps->settingsPayload(),
            'auto_import' => $autoImport->statusPayload(),
            'data_export' => $dataExport->summaryPayload(),
            'sports_settings' => $sports->settingsPayload(),
            'health_sources' => $healthSources->settingsPayload(),
            'segments_settings' => $this->segmentsSettingsSummary($settings),
            'mcp' => $mcpSettings->settingsPayload(),
        ])->toResponse($request);

        $response->headers->set('Cache-Control', 'no-store');

        return $response;
    }

    public function updateUnits(UpdateUnitsRequest $request, AppSettings $settings): RedirectResponse
    {
        $validated = $request->validated();
        $unitSystem = is_string($validated['unit_system'] ?? null)
            ? $validated['unit_system']
            : AppSettings::UNIT_METRIC;

        $settings->set('unit_system', $unitSystem);

        $message = 'Unit preferences updated.';
        $this->flashToast('success', $message);

        return back()->with('status', $message);
    }

    public function updateSports(UpdateSportsSettingsRequest $request, SportRegistry $sports): RedirectResponse
    {
        /** @var array<string, mixed> $validated */
        $validated = $request->validated();

        $sports->saveConfig($validated);

        $message = 'Sports configuration updated.';
        $this->flashToast('success', $message);

        return back()->with('status', $message);
    }

    public function updateHealthSources(UpdateHealthSourcesRequest $request, HealthSourceRegistry $healthSources): RedirectResponse
    {
        /** @var array<string, mixed> $sources */
        $sources = $request->validated('sources', []);

        $healthSources->saveConfig($sources);

        $message = 'Health data source preferences updated.';
        $this->flashToast('success', $message);

        return back()->with('status', $message);
    }

    public function updateSegments(
        UpdateSegmentsSettingsRequest $request,
        AppSettings $settings,
    ): RedirectResponse {
        $minEfforts = (int) $request->validated('min_efforts');

        $settings->set('segments_min_efforts', $minEfforts);

        if (Schema::hasTable('segments')) {
            /** @var list<string> $sports */
            $sports = Segment::query()
                ->climbs()
                ->distinct()
                ->pluck('sport_category')
                ->all();

            foreach ($sports as $sport) {
                RefreshSubClimbFlagsJob::dispatch($sport);
            }

            if (
                (bool) config('services.nominatim.enabled', true)
                && (bool) config('services.nominatim.auto_sync', true)
            ) {
                $unGeocodedIds = Segment::query()
                    ->awaitingGeocoding($minEfforts)
                    ->orderByDesc('effort_count')
                    ->orderBy('id')
                    ->limit(50)
                    ->pluck('id')
                    ->all();

                foreach ($unGeocodedIds as $segmentId) {
                    GeocodeSegmentJob::dispatch((int) $segmentId);
                }
            }
        }

        $message = "Auto-detected climb threshold updated to {$minEfforts} ".($minEfforts === 1 ? 'effort' : 'efforts').'.';
        $this->flashToast('success', $message);

        return back()->with('status', $message);
    }

    public function updateMcp(
        UpdateMcpSettingsRequest $request,
        McpSettings $mcpSettings,
    ): RedirectResponse {
        $webEnabled = (bool) $request->validated('web_enabled');

        if ($webEnabled && ! $mcpSettings->isWebCeilingOpen()) {
            return back()->withErrors([
                'web_enabled' => 'MCP HTTP endpoint is locked off by server environment configuration.',
            ]);
        }

        $mcpSettings->setWebEnabled($webEnabled);

        $message = $webEnabled ? 'MCP HTTP endpoint enabled.' : 'MCP HTTP endpoint disabled.';
        $this->flashToast('success', $message);

        return back()->with('status', $message);
    }

    public function rotateMcpToken(McpSettings $mcpSettings): RedirectResponse
    {
        if ($mcpSettings->isTokenManagedByEnv()) {
            return to_route('settings.index')->withErrors([
                'mcp_token' => 'MCP bearer token is managed via the MCP_TOKEN environment variable and cannot be rotated here.',
            ]);
        }

        $hadToken = $mcpSettings->hasToken();
        $token = $mcpSettings->generateToken();

        $payload = json_encode([
            'token' => $token,
            'expires_at' => now()->addSeconds(self::MCP_TOKEN_REVEAL_TTL_SECONDS)->timestamp,
        ], JSON_THROW_ON_ERROR);

        session()->put(self::MCP_PENDING_TOKEN_REVEAL_SESSION_KEY, Crypt::encryptString($payload));

        $message = $hadToken ? 'MCP bearer token rotated.' : 'MCP bearer token generated.';
        $this->flashToast('success', $message);

        return to_route('settings.index')->with('status', $message);
    }

    public function revokeMcpToken(McpSettings $mcpSettings): RedirectResponse
    {
        if ($mcpSettings->isTokenManagedByEnv()) {
            return back()->withErrors([
                'mcp_token' => 'MCP bearer token is managed via the MCP_TOKEN environment variable and cannot be revoked here.',
            ]);
        }

        $mcpSettings->revokeToken();
        session()->forget(self::MCP_PENDING_TOKEN_REVEAL_SESSION_KEY);

        $message = 'MCP bearer token revoked.';
        $this->flashToast('success', $message);

        return back()->with('status', $message);
    }

    private function consumePendingMcpTokenReveal(Request $request): ?string
    {
        if (! $request->hasSession()) {
            return null;
        }

        $encrypted = $request->session()->pull(self::MCP_PENDING_TOKEN_REVEAL_SESSION_KEY);

        if (! is_string($encrypted) || $encrypted === '') {
            return null;
        }

        try {
            $decrypted = Crypt::decryptString($encrypted);
            $decoded = json_decode($decrypted, true, 512, JSON_THROW_ON_ERROR);
        } catch (DecryptException|JsonException) {
            return null;
        }

        if (! is_array($decoded)) {
            return null;
        }

        $token = $decoded['token'] ?? null;
        $expiresAt = $decoded['expires_at'] ?? null;

        if (! is_string($token) || $token === '' || ! is_int($expiresAt)) {
            return null;
        }

        if (now()->timestamp > $expiresAt) {
            return null;
        }

        return $token;
    }

    /**
     * @return array{
     *     min_efforts: int,
     *     default_min_efforts: int,
     *     visible_climbs_count: int,
     *     tracked_climbs_count: int
     * }
     */
    private function segmentsSettingsSummary(AppSettings $settings): array
    {
        $minEfforts = $settings->segmentsMinEfforts();

        if (! Schema::hasTable('segments')) {
            return [
                'min_efforts' => $minEfforts,
                'default_min_efforts' => AppSettings::DEFAULT_SEGMENTS_MIN_EFFORTS,
                'visible_climbs_count' => 0,
                'tracked_climbs_count' => 0,
            ];
        }

        return [
            'min_efforts' => $minEfforts,
            'default_min_efforts' => AppSettings::DEFAULT_SEGMENTS_MIN_EFFORTS,
            'visible_climbs_count' => Segment::query()->climbs()->visible($minEfforts)->count(),
            'tracked_climbs_count' => Segment::query()->climbs()->where('is_climb_verified', true)->count(),
        ];
    }

    /**
     * @return array{
     *     last_completed_at: ?string,
     *     can_resume: bool,
     *     resume_cursor_date: ?string,
     *     resume_until_date: ?string,
     *     resume_include_intraday_hr: bool,
     *     last_error: ?string
     * }
     */
    private function backfillSummary(): array
    {
        if (! Schema::hasTable('sync_runs')) {
            return [
                'last_completed_at' => null,
                'can_resume' => false,
                'resume_cursor_date' => null,
                'resume_until_date' => null,
                'resume_include_intraday_hr' => false,
                'last_error' => null,
            ];
        }

        $latestBackfill = SyncRun::query()
            ->where('type', 'backfill')
            ->orderByDesc('id')
            ->first();

        $lastCompleted = SyncRun::query()
            ->where('type', 'backfill')
            ->where('status', 'completed')
            ->whereNotNull('finished_at')
            ->latest('finished_at')
            ->latest('id')
            ->first();

        $canResume = $latestBackfill !== null && $latestBackfill->isResumableBackfill();

        return [
            'last_completed_at' => $lastCompleted?->finished_at?->toIso8601String(),
            'can_resume' => $canResume,
            'resume_cursor_date' => $canResume ? $latestBackfill->cursor_date : null,
            'resume_until_date' => $canResume ? $latestBackfill->until_date : null,
            'resume_include_intraday_hr' => $canResume && $latestBackfill->include_intraday_hr,
            'last_error' => $latestBackfill?->status === 'failed' ? $latestBackfill->error_message : null,
        ];
    }

    /**
     * @return array{
     *     enabled: bool,
     *     host: string,
     *     is_public_endpoint: bool,
     *     is_commercial_endpoint: bool
     * }
     */
    private function weatherSettingsSummary(): array
    {
        $configuredHosts = [
            $this->resolveWeatherEndpointHost(config('services.open_meteo.forecast_url'), OpenMeteoConfig::DEFAULT_FORECAST_URL),
            $this->resolveWeatherEndpointHost(config('services.open_meteo.historical_forecast_url'), OpenMeteoConfig::DEFAULT_HISTORICAL_FORECAST_URL),
            $this->resolveWeatherEndpointHost(config('services.open_meteo.archive_url'), OpenMeteoConfig::DEFAULT_ARCHIVE_URL),
        ];

        $publicHosts = [
            $this->resolveWeatherEndpointHost(OpenMeteoConfig::DEFAULT_FORECAST_URL, OpenMeteoConfig::DEFAULT_FORECAST_URL),
            $this->resolveWeatherEndpointHost(OpenMeteoConfig::DEFAULT_HISTORICAL_FORECAST_URL, OpenMeteoConfig::DEFAULT_HISTORICAL_FORECAST_URL),
            $this->resolveWeatherEndpointHost(OpenMeteoConfig::DEFAULT_ARCHIVE_URL, OpenMeteoConfig::DEFAULT_ARCHIVE_URL),
        ];

        $allPublic = true;
        $allOpenMeteo = true;
        /** @var list<string> $selfHostedHosts */
        $selfHostedHosts = [];

        foreach ($configuredHosts as $host) {
            if (! in_array($host, $publicHosts, true)) {
                $allPublic = false;
            }

            if ($host !== 'open-meteo.com' && ! str_ends_with($host, '.open-meteo.com')) {
                $allOpenMeteo = false;
                $selfHostedHosts[] = $host;
            }
        }

        $isCommercial = ! $allPublic && $allOpenMeteo;

        if ($allPublic) {
            $displayHost = 'open-meteo.com';
        } elseif ($selfHostedHosts !== []) {
            $displayHost = implode(', ', array_values(array_unique($selfHostedHosts)));
        } else {
            $displayHost = implode(', ', array_values(array_unique($configuredHosts)));
        }

        return [
            'enabled' => (bool) config('services.open_meteo.enabled', true),
            'host' => $displayHost,
            'is_public_endpoint' => $allPublic,
            'is_commercial_endpoint' => $isCommercial,
        ];
    }

    private function resolveWeatherEndpointHost(mixed $configured, string $defaultUrl): string
    {
        $url = is_string($configured) && trim($configured) !== '' ? trim($configured) : $defaultUrl;
        $host = parse_url($url, PHP_URL_HOST);

        if (is_string($host) && trim($host) !== '') {
            return strtolower(trim($host));
        }

        $fallbackHost = parse_url($defaultUrl, PHP_URL_HOST);

        return is_string($fallbackHost) && trim($fallbackHost) !== ''
            ? strtolower(trim($fallbackHost))
            : 'open-meteo.com';
    }
}

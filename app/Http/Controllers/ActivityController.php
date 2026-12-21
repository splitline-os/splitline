<?php

namespace App\Http\Controllers;

use App\Http\Requests\UpdateActivityDisciplineRequest;
use App\Models\Activity;
use App\Services\Activities\ActivityDeletionService;
use App\Services\Activities\ActivityExclusionService;
use App\Services\Activities\ActivityQueryService;
use App\Services\Garmin\ActivityStreamSyncService;
use App\Services\Weather\ActivityWeatherSyncService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;
use Throwable;

class ActivityController extends Controller
{
    public function index(Request $request, ActivityQueryService $service): Response
    {
        return Inertia::render(
            'Activities/Index',
            $service->list($request->only([
                'search',
                'sport',
                'range',
                'end',
                'from',
                'to',
                'pr',
                'favorite',
                'excluded',
                'view',
                'month',
                'sort',
                'dir',
            ])),
        );
    }

    public function show(Activity $activity, ActivityQueryService $service): Response
    {
        return Inertia::render(
            'Activities/Show',
            $service->detail($activity),
        );
    }

    public function updateDiscipline(
        UpdateActivityDisciplineRequest $request,
        Activity $activity,
        ActivityStreamSyncService $streamSync,
    ): RedirectResponse {
        $validated = $request->validated();
        $disciplineOverride = $validated['discipline_override'] ?? null;

        $activity->update([
            'discipline_override' => is_string($disciplineOverride) ? $disciplineOverride : null,
        ]);

        $streamSync->recalculateBestEfforts($activity);

        $message = 'Activity discipline updated.';
        $this->flashToast('success', $message);

        return back()->with('status', $message);
    }

    public function toggleFavorite(Activity $activity): RedirectResponse
    {
        $nextFavorite = ! $activity->is_favorite;

        $activity->update([
            'favorite_override' => $nextFavorite,
            'is_favorite' => $nextFavorite,
        ]);

        $this->flashToast('success', $nextFavorite ? 'Added to favorites.' : 'Removed from favorites.');

        return back();
    }

    public function syncStreams(Activity $activity, ActivityStreamSyncService $streamSync): RedirectResponse
    {
        if ($activity->isExcluded()) {
            $message = 'Restore this activity before syncing its streams.';
            $this->flashToast('warning', $message);

            return back()->with('status', $message);
        }

        try {
            $streamSync->sync($activity);
        } catch (Throwable $exception) {
            $message = 'Failed to sync activity streams: '.$exception->getMessage();
            $this->flashToast('error', $message);

            return back()->with('status', $message);
        }

        $message = 'Activity streams synced.';
        $this->flashToast('success', $message);

        return back()->with('status', $message);
    }

    public function syncWeather(Activity $activity, ActivityWeatherSyncService $weatherSync): RedirectResponse
    {
        if (! (bool) config('services.open_meteo.enabled', true)) {
            $message = 'Weather lookups are disabled (OPEN_METEO_ENABLED=false).';
            $this->flashToast('error', $message);

            return back()->with('status', $message);
        }

        if (! $weatherSync->isEligible($activity)) {
            $message = 'Weather is only available for outdoor activities with GPS coordinates.';
            $this->flashToast('warning', $message);

            return back()->with('status', $message);
        }

        try {
            $weather = $weatherSync->sync($activity, force: true);
        } catch (Throwable $exception) {
            $message = 'Failed to sync activity weather: '.$exception->getMessage();
            $this->flashToast('error', $message);

            return back()->with('status', $message);
        }

        if ($weather === null) {
            $message = 'No weather data available for this activity.';
            $this->flashToast('info', $message);

            return back()->with('status', $message);
        }

        $message = 'Activity weather updated.';
        $this->flashToast('success', $message);

        return back()->with('status', $message);
    }

    public function exclude(Activity $activity, ActivityExclusionService $exclusions): RedirectResponse
    {
        $exclusions->exclude($activity);

        $message = 'Activity excluded from stats. It will not be re-synced and can be restored anytime.';
        $this->flashToast('success', $message);

        return back()->with('status', $message);
    }

    public function restore(Activity $activity, ActivityExclusionService $exclusions): RedirectResponse
    {
        $exclusions->restore($activity);

        $message = 'Activity restored to stats.';
        $this->flashToast('success', $message);

        return back()->with('status', $message);
    }

    public function destroy(Request $request, Activity $activity, ActivityDeletionService $deletions): RedirectResponse
    {
        $name = $activity->name;
        $wasExcluded = $activity->isExcluded();

        $deletions->delete($activity);

        $message = "Activity \"{$name}\" deleted.";
        $this->flashToast('success', $message);

        $previousUrl = url()->previous();
        $previousHost = parse_url($previousUrl, PHP_URL_HOST);
        $previousPath = parse_url($previousUrl, PHP_URL_PATH);

        if (
            $previousPath === '/activities'
            && ($previousHost === null || $previousHost === $request->getHost())
        ) {
            return back()->with('status', $message);
        }

        $routeParameters = $wasExcluded && Activity::onlyExcluded()->exists()
            ? ['excluded' => 1]
            : [];

        return to_route('activities.index', $routeParameters)->with('status', $message);
    }
}

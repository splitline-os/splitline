<?php

use App\Http\Controllers\ActivityComparisonController;
use App\Http\Controllers\ActivityController;
use App\Http\Controllers\BestEffortController;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\ExportController;
use App\Http\Controllers\FitnessController;
use App\Http\Controllers\HealthMetricController;
use App\Http\Controllers\HeatmapController;
use App\Http\Controllers\InsightsController;
use App\Http\Controllers\PersonalBestsController;
use App\Http\Controllers\RecapController;
use App\Http\Controllers\RouteController;
use App\Http\Controllers\SegmentController;
use App\Http\Controllers\SportsController;
use App\Http\Controllers\SyncController;
use App\Http\Middleware\HandleInertiaRequests;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\Support\Facades\Route;
use Illuminate\View\Middleware\ShareErrorsFromSession;

Route::get('/', DashboardController::class)->name('dashboard');
Route::redirect('/dashboard', '/');

Route::get('/health/{metric}', [HealthMetricController::class, 'show'])->name('health.show');
Route::get('/fitness', [FitnessController::class, 'index'])->name('fitness.index');
Route::get('/insights', [InsightsController::class, 'index'])->name('insights.index');
Route::get('/records', [PersonalBestsController::class, 'index'])->name('records.index');
Route::get('/recap', [RecapController::class, 'index'])->name('recap.index');

Route::get('/exports/backup', [ExportController::class, 'backup'])->middleware('throttle:6,1')->name('exports.backup');
Route::get('/exports/activities', [ExportController::class, 'activities'])->name('exports.activities');

Route::get('/activities', [ActivityController::class, 'index'])->name('activities.index');
Route::get('/activities/compare', [ActivityComparisonController::class, 'index'])->name('activities.compare');
Route::get('/activities/compare/candidates', [ActivityComparisonController::class, 'candidates'])
    ->withoutMiddleware([
        StartSession::class,
        ShareErrorsFromSession::class,
        PreventRequestForgery::class,
        HandleInertiaRequests::class,
    ])
    ->name('activities.compare.candidates');
Route::get('/activities/{activity}', [ActivityController::class, 'show'])->name('activities.show');
Route::delete('/activities/{activity}', [ActivityController::class, 'destroy'])->name('activities.destroy');
Route::get('/activities/{activity}/export/gpx', [ExportController::class, 'activityGpx'])->name('activities.export.gpx');
Route::get('/activities/{activity}/export/original', [ExportController::class, 'activityOriginal'])->name('activities.export.original');
Route::patch('/activities/{activity}/discipline', [ActivityController::class, 'updateDiscipline'])->name('activities.discipline.update');
Route::post('/activities/{activity}/favorite', [ActivityController::class, 'toggleFavorite'])->name('activities.favorite.toggle');
Route::post('/activities/{activity}/sync-streams', [ActivityController::class, 'syncStreams'])->middleware('throttle:web-sync')->name('activities.streams.sync');
Route::post('/activities/{activity}/sync-weather', [ActivityController::class, 'syncWeather'])->middleware('throttle:web-sync')->name('activities.weather.sync');
Route::post('/activities/{activity}/exclude', [ActivityController::class, 'exclude'])->name('activities.exclude');
Route::post('/activities/{activity}/restore', [ActivityController::class, 'restore'])->name('activities.restore');

Route::get('/running', [SportsController::class, 'running'])->name('running.index');
Route::get('/running/{discipline}', [SportsController::class, 'runningDiscipline'])->name('running.discipline');
Route::get('/cycling', [SportsController::class, 'cycling'])->name('cycling.index');
Route::get('/cycling/{discipline}', [SportsController::class, 'cyclingDiscipline'])->name('cycling.discipline');
Route::get('/sports/{sport}', [SportsController::class, 'show'])->name('sports.show');
Route::post('/sports/reclassify', [SportsController::class, 'bulkReclassify'])->name('sports.reclassify');
Route::patch('/best-efforts/{bestEffort}', [BestEffortController::class, 'update'])->name('best-efforts.update');

Route::get('/heatmap', [HeatmapController::class, 'index'])->name('heatmap.index');
Route::get('/heatmap/explorer', [HeatmapController::class, 'explorer'])
    ->withoutMiddleware([
        StartSession::class,
        ShareErrorsFromSession::class,
        PreventRequestForgery::class,
        HandleInertiaRequests::class,
    ])
    ->name('heatmap.explorer');
Route::post('/heatmap/sync-streams', [HeatmapController::class, 'syncStreams'])->middleware('throttle:web-sync')->name('heatmap.streams.sync');

Route::get('/routes', [RouteController::class, 'index'])->name('routes.index');
Route::post('/routes/scan', [RouteController::class, 'scan'])->middleware('throttle:web-sync')->name('routes.scan');
Route::get('/routes/{routeCluster}', [RouteController::class, 'show'])->name('routes.show');
Route::patch('/routes/{routeCluster}', [RouteController::class, 'update'])->name('routes.update');
Route::delete('/routes/{routeCluster}/activities/{activity}', [RouteController::class, 'unlinkActivity'])->name('routes.activities.unlink');

Route::get('/segments', [SegmentController::class, 'index'])->name('segments.index');
Route::post('/segments', [SegmentController::class, 'store'])->name('segments.store');
Route::post('/segments/scan', [SegmentController::class, 'scan'])->middleware('throttle:web-sync')->name('segments.scan');
Route::get('/segments/{segment}', [SegmentController::class, 'show'])->name('segments.show');
Route::patch('/segments/{segment}', [SegmentController::class, 'update'])->name('segments.update');
Route::delete('/segments/{segment}', [SegmentController::class, 'destroy'])->name('segments.destroy');

Route::post('/sync', [SyncController::class, 'store'])->middleware('throttle:web-sync')->name('sync.store');
Route::post('/sync/backfill', [SyncController::class, 'backfill'])->middleware('throttle:web-sync')->name('sync.backfill');
Route::post('/sync/enrichments', [SyncController::class, 'queueEnrichments'])->middleware('throttle:web-sync')->name('sync.enrichments');
Route::get('/sync/status', [SyncController::class, 'status'])
    ->withoutMiddleware([
        StartSession::class,
        ShareErrorsFromSession::class,
        PreventRequestForgery::class,
        HandleInertiaRequests::class,
    ])
    ->name('sync.status');

require __DIR__.'/settings.php';

<?php

use App\Services\Export\DataExportService;
use App\Services\Garmin\GarminSyncService;
use Illuminate\Support\Facades\Schedule;

Schedule::command('garmin:sync --days='.GarminSyncService::SCHEDULED_INCREMENTAL_DAYS)
    ->everyThirtyMinutes()
    ->withoutOverlapping()
    ->when(fn (): bool => GarminSyncService::isConfigured());

Schedule::command('garmin:sync --days='.GarminSyncService::DEFAULT_INCREMENTAL_DAYS)
    ->dailyAt('03:15')
    ->withoutOverlapping()
    ->when(fn (): bool => GarminSyncService::isConfigured());

Schedule::command('routes:match --queue')
    ->hourly()
    ->withoutOverlapping();

Schedule::command('segments:scan --queue')
    ->hourly()
    ->withoutOverlapping();

Schedule::command('activities:compute-derived-metrics --queue')
    ->hourly()
    ->withoutOverlapping();

Schedule::command('activities:reprocess-streams --queue')
    ->hourly()
    ->withoutOverlapping();

Schedule::command('geocode:sync --queue')
    ->hourly()
    ->withoutOverlapping()
    ->when(fn (): bool => (bool) config('services.nominatim.enabled', true));

Schedule::command('import:scan')
    ->everyFiveMinutes()
    ->withoutOverlapping()
    ->when(fn (): bool => trim((string) config('services.auto_import.dir', '')) !== '');

Schedule::call(fn (DataExportService $exports): int => $exports->pruneStaleBackupSnapshots())
    ->name('exports:prune-backup-snapshots')
    ->hourly()
    ->withoutOverlapping();

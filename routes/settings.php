<?php

use App\Http\Controllers\AutoImportController;
use App\Http\Controllers\SettingsController;
use Illuminate\Support\Facades\Route;

Route::get('/settings', [SettingsController::class, 'index'])->name('settings.index');
Route::patch('/settings/units', [SettingsController::class, 'updateUnits'])->name('settings.units.update');
Route::patch('/settings/sports', [SettingsController::class, 'updateSports'])->name('settings.sports.update');
Route::patch('/settings/health-sources', [SettingsController::class, 'updateHealthSources'])->name('settings.health-sources.update');
Route::patch('/settings/segments', [SettingsController::class, 'updateSegments'])->name('settings.segments.update');
Route::patch('/settings/mcp', [SettingsController::class, 'updateMcp'])->name('settings.mcp.update');
Route::post('/settings/mcp/token', [SettingsController::class, 'rotateMcpToken'])->name('settings.mcp.token.rotate');
Route::delete('/settings/mcp/token', [SettingsController::class, 'revokeMcpToken'])->name('settings.mcp.token.revoke');
Route::post('/settings/auto-import/scan', [AutoImportController::class, 'scan'])->middleware('throttle:web-sync')->name('settings.auto-import.scan');

Route::redirect('/settings/appearance', '/settings')->name('appearance.edit');

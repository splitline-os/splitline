<?php

namespace App\Http\Controllers;

use App\Http\Requests\AssignActivityGearRequest;
use App\Http\Requests\StoreGearItemRequest;
use App\Http\Requests\UpdateGearItemRequest;
use App\Models\Activity;
use App\Models\GearItem;
use App\Services\Gear\GearService;
use App\Support\AppSettings;
use Carbon\CarbonImmutable;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;

class GearController extends Controller
{
    public function index(GearService $service): Response
    {
        return Inertia::render('Gear/Index', $service->list());
    }

    public function store(StoreGearItemRequest $request, GearService $service): RedirectResponse
    {
        $attributes = $this->extractAttributes($request->validated());

        /** @var GearItem $gearItem */
        $gearItem = DB::transaction(function () use ($attributes): GearItem {
            if ($attributes['default_sport'] !== null) {
                GearItem::query()
                    ->active()
                    ->where('default_sport', $attributes['default_sport'])
                    ->update(['default_sport' => null]);
            }

            return GearItem::query()->create($attributes);
        });

        if ($gearItem->sensor_serial !== null) {
            $service->backfillActivitiesForSensorSerial($gearItem);
        }

        $message = 'Gear item added.';
        $this->flashToast('success', $message);

        return back()->with('status', $message);
    }

    public function update(UpdateGearItemRequest $request, GearItem $gearItem, GearService $service): RedirectResponse
    {
        $attributes = $this->extractAttributes($request->validated());
        $previousSerial = $gearItem->sensor_serial;

        if ($gearItem->isRetired()) {
            $attributes['default_sport'] = null;
        }

        DB::transaction(function () use ($gearItem, $attributes): void {
            if ($attributes['default_sport'] !== null) {
                GearItem::query()
                    ->active()
                    ->where('default_sport', $attributes['default_sport'])
                    ->whereKeyNot($gearItem->id)
                    ->update(['default_sport' => null]);
            }

            $gearItem->update($attributes);
        });

        if (
            ! $gearItem->isRetired()
            && $gearItem->sensor_serial !== null
            && $gearItem->sensor_serial !== $previousSerial
        ) {
            $service->backfillActivitiesForSensorSerial($gearItem);
        }

        $message = 'Gear item updated.';
        $this->flashToast('success', $message);

        return back()->with('status', $message);
    }

    public function toggleRetire(GearItem $gearItem, AppSettings $settings): RedirectResponse
    {
        if ($gearItem->isRetired()) {
            $gearItem->update([
                'retired_at' => null,
            ]);

            $message = 'Gear item reactivated.';
            $this->flashToast('success', $message);

            return back()->with('status', $message);
        }

        $timezone = $settings->displayTimezone();

        $gearItem->update([
            'retired_at' => CarbonImmutable::now($timezone)->format('Y-m-d'),
            'default_sport' => null,
        ]);

        $message = 'Gear item retired.';
        $this->flashToast('success', $message);

        return back()->with('status', $message);
    }

    public function destroy(GearItem $gearItem): RedirectResponse
    {
        $gearItem->delete();

        $message = 'Gear item deleted.';
        $this->flashToast('success', $message);

        return back()->with('status', $message);
    }

    public function assignToActivity(
        AssignActivityGearRequest $request,
        Activity $activity,
        GearService $service,
    ): RedirectResponse {
        $validated = $request->validated();
        $rawId = $validated['gear_item_id'] ?? null;
        $gearItemId = is_numeric($rawId) ? (int) $rawId : null;

        $service->assignToActivity($activity, $gearItemId);

        $message = $gearItemId !== null ? 'Activity gear updated.' : 'Activity gear cleared.';
        $this->flashToast('success', $message);

        return back()->with('status', $message);
    }

    /**
     * @param  array<string, mixed>  $validated
     * @return array{
     *     name: string,
     *     brand: ?string,
     *     model: ?string,
     *     type: string,
     *     default_sport: ?string,
     *     sensor_serial: ?string,
     *     initial_distance_meters: float,
     *     max_distance_meters: ?float,
     *     purchased_at: ?string,
     *     notes: ?string
     * }
     */
    private function extractAttributes(array $validated): array
    {
        $initialKm = $validated['initial_distance_km'] ?? null;
        $maxKm = $validated['max_distance_km'] ?? null;

        return [
            'name' => trim((string) $validated['name']),
            'brand' => $this->nullableTrimmedString($validated['brand'] ?? null),
            'model' => $this->nullableTrimmedString($validated['model'] ?? null),
            'type' => (string) $validated['type'],
            'default_sport' => $this->nullableTrimmedString($validated['default_sport'] ?? null),
            'sensor_serial' => $this->nullableTrimmedString($validated['sensor_serial'] ?? null),
            'initial_distance_meters' => is_numeric($initialKm) ? round((float) $initialKm * 1000.0, 1) : 0.0,
            'max_distance_meters' => is_numeric($maxKm) ? round((float) $maxKm * 1000.0, 1) : null,
            'purchased_at' => $this->nullableTrimmedString($validated['purchased_at'] ?? null),
            'notes' => $this->nullableTrimmedString($validated['notes'] ?? null),
        ];
    }

    private function nullableTrimmedString(mixed $value): ?string
    {
        if (! is_string($value)) {
            return null;
        }

        $trimmed = trim($value);

        return $trimmed !== '' ? $trimmed : null;
    }
}

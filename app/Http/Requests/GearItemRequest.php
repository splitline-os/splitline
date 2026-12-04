<?php

namespace App\Http\Requests;

use App\Support\SportRegistry;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Unique;

abstract class GearItemRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        if (! $this->has('sensor_serial')) {
            return;
        }

        $rawSerial = $this->input('sensor_serial');

        if (is_string($rawSerial)) {
            $trimmed = trim($rawSerial);
            $this->merge([
                'sensor_serial' => $trimmed !== '' ? $trimmed : null,
            ]);
        }
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, list<mixed>>
     */
    public function rules(SportRegistry $sports): array
    {
        return [
            'name' => ['required', 'string', 'max:120'],
            'brand' => ['nullable', 'string', 'max:80'],
            'model' => ['nullable', 'string', 'max:80'],
            'type' => ['required', 'string', 'in:'.implode(',', $sports->validGearTypes())],
            'default_sport' => ['nullable', 'string', 'in:'.implode(',', $sports->validGearDefaultSports())],
            'sensor_serial' => ['nullable', 'string', 'max:64', $this->sensorSerialUniqueRule()],
            'initial_distance_km' => ['nullable', 'numeric', 'min:0', 'max:200000'],
            'max_distance_km' => ['nullable', 'numeric', 'min:1', 'max:500000'],
            'purchased_at' => ['nullable', 'date_format:Y-m-d'],
            'notes' => ['nullable', 'string', 'max:1000'],
        ];
    }

    protected function sensorSerialUniqueRule(): Unique
    {
        return Rule::unique('gear_items', 'sensor_serial');
    }
}

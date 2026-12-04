<?php

namespace App\Http\Requests;

use App\Services\Activities\ActivityComparisonCandidateService;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

class CompareCandidatesRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, list<string>>
     */
    public function rules(): array
    {
        return [
            'exclude_ids' => ['nullable', 'array', 'max:10'],
            'exclude_ids.*' => ['integer', 'min:1'],
            'baseline_id' => ['nullable', 'integer', 'min:1'],
            'search' => ['nullable', 'string', 'max:120'],
            'sport' => ['nullable', 'string', 'max:40', 'regex:/^[a-z0-9_]+$/'],
            'year' => ['nullable', 'integer', 'min:1990', 'max:2100'],
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d'],
            'min_distance_m' => ['nullable', 'numeric', 'min:0', 'max:1000000'],
            'max_distance_m' => ['nullable', 'numeric', 'min:0', 'max:1000000'],
            'similar_distance' => ['nullable', 'boolean'],
            'min_hr' => ['nullable', 'integer', 'min:30', 'max:250'],
            'max_hr' => ['nullable', 'integer', 'min:30', 'max:250'],
            'effort' => ['nullable', 'string', 'max:32', 'regex:/^[a-z0-9_]+$/'],
            'pr_only' => ['nullable', 'boolean'],
            'has_streams' => ['nullable', 'boolean'],
            'favorite' => ['nullable', 'boolean'],
            'same_route' => ['nullable', 'boolean'],
            'indoor' => ['nullable', 'string', 'in:all,outdoor,indoor'],
            'sort' => [
                'nullable',
                'string',
                'in:recent,fastest,effort_fastest,effort_hr_asc,hr_asc,hr_desc,distance_desc,distance_asc,closest_distance,closest_pace',
            ],
            'page' => ['nullable', 'integer', 'min:1', 'max:1000'],
            'per_page' => ['nullable', 'integer', 'min:5', 'max:'.ActivityComparisonCandidateService::MAX_PER_PAGE],
        ];
    }

    /**
     * Validate paired min/max bounds so inverted ranges fail cleanly with 422.
     *
     * @return list<callable(Validator): void>
     */
    public function after(): array
    {
        return [
            function (Validator $validator): void {
                if ($validator->errors()->isNotEmpty()) {
                    return;
                }

                $from = $this->input('from');
                $to = $this->input('to');

                if (is_string($from) && $from !== '' && is_string($to) && $to !== '' && $to < $from) {
                    $validator->errors()->add('to', 'The end date must be on or after the start date.');
                }

                $minDistance = $this->input('min_distance_m');
                $maxDistance = $this->input('max_distance_m');

                if (is_numeric($minDistance) && is_numeric($maxDistance) && (float) $maxDistance < (float) $minDistance) {
                    $validator->errors()->add('max_distance_m', 'The maximum distance must be greater than or equal to the minimum distance.');
                }

                $minHr = $this->input('min_hr');
                $maxHr = $this->input('max_hr');

                if (is_numeric($minHr) && is_numeric($maxHr) && (int) $maxHr < (int) $minHr) {
                    $validator->errors()->add('max_hr', 'The maximum heart rate must be greater than or equal to the minimum heart rate.');
                }
            },
        ];
    }

    protected function prepareForValidation(): void
    {
        $merged = [];

        $excludeIds = $this->query('exclude_ids');

        if (is_string($excludeIds)) {
            $merged['exclude_ids'] = array_values(array_filter(
                array_map(trim(...), explode(',', $excludeIds)),
                static fn (string $id): bool => $id !== '',
            ));
        }

        foreach (['similar_distance', 'pr_only', 'has_streams', 'favorite', 'same_route'] as $boolField) {
            if ($this->query->has($boolField)) {
                $raw = $this->query($boolField);

                if (is_string($raw)) {
                    $normalized = filter_var($raw, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);

                    if ($normalized !== null) {
                        $merged[$boolField] = $normalized;
                    }
                }
            }
        }

        if ($merged !== []) {
            $this->merge($merged);
        }
    }

    /**
     * @return array{
     *     exclude_ids: list<int>,
     *     baseline_id: ?int,
     *     search: ?string,
     *     sport: ?string,
     *     year: ?int,
     *     from: ?string,
     *     to: ?string,
     *     min_distance_m: ?float,
     *     max_distance_m: ?float,
     *     similar_distance: bool,
     *     min_hr: ?int,
     *     max_hr: ?int,
     *     effort: ?string,
     *     pr_only: bool,
     *     has_streams: bool,
     *     favorite: bool,
     *     same_route: bool,
     *     indoor: string,
     *     sort: string,
     *     page: int,
     *     per_page: int
     * }
     */
    public function filters(): array
    {
        /** @var array<string, mixed> $validated */
        $validated = $this->validated();

        /** @var list<int|string> $rawExclude */
        $rawExclude = is_array($validated['exclude_ids'] ?? null) ? $validated['exclude_ids'] : [];

        return [
            'exclude_ids' => array_values(array_unique(array_map(intval(...), $rawExclude))),
            'baseline_id' => isset($validated['baseline_id']) ? (int) $validated['baseline_id'] : null,
            'search' => is_string($validated['search'] ?? null) ? $validated['search'] : null,
            'sport' => is_string($validated['sport'] ?? null) ? $validated['sport'] : null,
            'year' => isset($validated['year']) ? (int) $validated['year'] : null,
            'from' => is_string($validated['from'] ?? null) ? $validated['from'] : null,
            'to' => is_string($validated['to'] ?? null) ? $validated['to'] : null,
            'min_distance_m' => isset($validated['min_distance_m']) ? (float) $validated['min_distance_m'] : null,
            'max_distance_m' => isset($validated['max_distance_m']) ? (float) $validated['max_distance_m'] : null,
            'similar_distance' => (bool) ($validated['similar_distance'] ?? false),
            'min_hr' => isset($validated['min_hr']) ? (int) $validated['min_hr'] : null,
            'max_hr' => isset($validated['max_hr']) ? (int) $validated['max_hr'] : null,
            'effort' => is_string($validated['effort'] ?? null) ? $validated['effort'] : null,
            'pr_only' => (bool) ($validated['pr_only'] ?? false),
            'has_streams' => (bool) ($validated['has_streams'] ?? false),
            'favorite' => (bool) ($validated['favorite'] ?? false),
            'same_route' => (bool) ($validated['same_route'] ?? false),
            'indoor' => is_string($validated['indoor'] ?? null) ? $validated['indoor'] : 'all',
            'sort' => is_string($validated['sort'] ?? null) ? $validated['sort'] : 'recent',
            'page' => isset($validated['page']) ? (int) $validated['page'] : 1,
            'per_page' => isset($validated['per_page'])
                ? (int) $validated['per_page']
                : ActivityComparisonCandidateService::DEFAULT_PER_PAGE,
        ];
    }
}

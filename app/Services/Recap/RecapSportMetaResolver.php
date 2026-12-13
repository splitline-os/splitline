<?php

namespace App\Services\Recap;

use App\Support\SportRegistry;

class RecapSportMetaResolver
{
    /**
     * @var list<string>
     */
    private const array TOP_SPORT_CATEGORIES = [
        'running',
        'biking',
        'swimming',
        'walking',
        'hiking',
        'strength',
        'snow',
        'water',
        'other',
    ];

    public function __construct(
        private readonly SportRegistry $sportRegistry,
    ) {}

    public function normalizeCategory(?string $sportCategory): string
    {
        $normalized = strtolower(trim((string) $sportCategory));

        if (in_array($normalized, self::TOP_SPORT_CATEGORIES, true)) {
            return $normalized;
        }

        return 'other';
    }

    /**
     * @return array{label: string, accent_hex: string}
     */
    public function resolveMeta(string $sportCategory): array
    {
        $entry = $this->sportRegistry->get($sportCategory);

        if ($entry !== null) {
            return [
                'label' => $entry['label'],
                'accent_hex' => $entry['accent_hex'],
            ];
        }

        return [
            'label' => 'Other',
            'accent_hex' => '#71717a',
        ];
    }

    public function registry(): SportRegistry
    {
        return $this->sportRegistry;
    }
}

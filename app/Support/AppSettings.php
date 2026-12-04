<?php

namespace App\Support;

use App\Models\AppSetting;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class AppSettings
{
    public const string UNIT_METRIC = 'metric';

    public const string UNIT_IMPERIAL = 'imperial';

    public const int DEFAULT_SEGMENTS_MIN_EFFORTS = 5;

    public const int MIN_SEGMENTS_MIN_EFFORTS = 1;

    public const int MAX_SEGMENTS_MIN_EFFORTS = 50;

    /** @var array<string, mixed>|null */
    private ?array $memo = null;

    private ?int $memoTransactionLevel = null;

    private ?bool $tableExists = null;

    public function get(string $key, mixed $default = null): mixed
    {
        $all = $this->all();

        if (! array_key_exists($key, $all)) {
            return $default;
        }

        return $all[$key];
    }

    /**
     * @param  list<string>  $keys
     * @return array<string, mixed>
     */
    public function getMany(array $keys): array
    {
        if ($keys === []) {
            return [];
        }

        $all = $this->all();
        $result = [];

        foreach ($keys as $key) {
            if (array_key_exists($key, $all)) {
                $result[$key] = $all[$key];
            }
        }

        return $result;
    }

    public function set(string $key, mixed $value): void
    {
        if (! $this->hasTable()) {
            return;
        }

        AppSetting::query()->updateOrCreate(
            ['key' => $key],
            ['value' => $value],
        );

        if ($this->memo !== null) {
            if (DB::transactionLevel() !== $this->memoTransactionLevel) {
                $this->memo = null;
                $this->memoTransactionLevel = null;
            } else {
                $this->memo[$key] = $value;
            }
        }
    }

    /**
     * @param  array<string, mixed>  $values
     */
    public function setMany(array $values): void
    {
        if ($values === [] || ! $this->hasTable()) {
            return;
        }

        DB::transaction(static function () use ($values): void {
            foreach ($values as $key => $value) {
                AppSetting::query()->updateOrCreate(
                    ['key' => $key],
                    ['value' => $value],
                );
            }
        });

        if ($this->memo !== null) {
            if (DB::transactionLevel() !== $this->memoTransactionLevel) {
                $this->memo = null;
                $this->memoTransactionLevel = null;
            } else {
                foreach ($values as $key => $value) {
                    $this->memo[$key] = $value;
                }
            }
        }
    }

    public function forget(string $key): void
    {
        if (! $this->hasTable()) {
            return;
        }

        AppSetting::query()->where('key', $key)->delete();

        if ($this->memo !== null) {
            if (DB::transactionLevel() !== $this->memoTransactionLevel) {
                $this->memo = null;
                $this->memoTransactionLevel = null;
            } else {
                unset($this->memo[$key]);
            }
        }
    }

    /**
     * @param  list<string>  $keys
     */
    public function forgetMany(array $keys): void
    {
        if ($keys === [] || ! $this->hasTable()) {
            return;
        }

        AppSetting::query()->whereIn('key', $keys)->delete();

        if ($this->memo !== null) {
            if (DB::transactionLevel() !== $this->memoTransactionLevel) {
                $this->memo = null;
                $this->memoTransactionLevel = null;
            } else {
                foreach ($keys as $key) {
                    unset($this->memo[$key]);
                }
            }
        }
    }

    public function flushMemo(): void
    {
        $this->memo = null;
        $this->memoTransactionLevel = null;
        $this->tableExists = null;
    }

    /**
     * @return 'metric'|'imperial'
     */
    public function unitSystem(): string
    {
        $configured = $this->get('unit_system');

        if ($configured === self::UNIT_IMPERIAL || $configured === self::UNIT_METRIC) {
            return $configured;
        }

        $envDefault = strtolower((string) config('app.default_units', self::UNIT_METRIC));

        return $envDefault === self::UNIT_IMPERIAL ? self::UNIT_IMPERIAL : self::UNIT_METRIC;
    }

    public function isImperial(): bool
    {
        return $this->unitSystem() === self::UNIT_IMPERIAL;
    }

    public function segmentsMinEfforts(): int
    {
        $configured = $this->get('segments_min_efforts');

        if (is_numeric($configured)) {
            $value = (int) $configured;

            if ($value >= self::MIN_SEGMENTS_MIN_EFFORTS && $value <= self::MAX_SEGMENTS_MIN_EFFORTS) {
                return $value;
            }
        }

        return self::DEFAULT_SEGMENTS_MIN_EFFORTS;
    }

    public function displayTimezone(): string
    {
        $timezone = config('app.display_timezone', 'UTC');

        return is_string($timezone) && $timezone !== '' ? $timezone : 'UTC';
    }

    /**
     * @return array<string, mixed>
     */
    public function all(): array
    {
        $transactionLevel = DB::transactionLevel();

        if ($this->memo !== null && $this->memoTransactionLevel === $transactionLevel) {
            return $this->memo;
        }

        if (! $this->hasTable()) {
            $this->memoTransactionLevel = $transactionLevel;

            return $this->memo = [];
        }

        /** @var array<string, mixed> $rows */
        $rows = AppSetting::query()
            ->get(['key', 'value'])
            ->mapWithKeys(fn (AppSetting $setting): array => [$setting->key => $setting->value])
            ->all();

        $this->memoTransactionLevel = $transactionLevel;

        return $this->memo = $rows;
    }

    public function hasTable(): bool
    {
        if ($this->tableExists === null) {
            $this->tableExists = Schema::hasTable('app_settings');
        }

        return $this->tableExists;
    }
}

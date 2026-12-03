<?php

namespace App\Support;

use App\Models\AppSetting;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;

class McpSettings
{
    public const string KEY_WEB_ENABLED = 'mcp.web_enabled';

    public const string KEY_TOKEN_HASH = 'mcp.token_hash';

    public const string KEY_TOKEN_LAST4 = 'mcp.token_last4';

    public const string KEY_TOKEN_CREATED_AT = 'mcp.token_created_at';

    public const string STDIO_COMMAND = 'php artisan mcp:start splitline';

    public const string DOCKER_STDIO_COMMAND = 'docker exec -i splitline php artisan mcp:start splitline';

    public const int MIN_RECOMMENDED_TOKEN_LENGTH = 32;

    public const int DEFAULT_RATE_LIMIT_PER_MINUTE = 120;

    private static bool $hasAppSettingsTable = false;

    public function isEnabled(): bool
    {
        return (bool) config('splitline_mcp.enabled', true);
    }

    public function isWebCeilingOpen(): bool
    {
        return $this->isEnabled() && (bool) config('splitline_mcp.web_enabled', true);
    }

    public function isWebEnabled(): bool
    {
        return $this->isWebCeilingOpen() && (bool) $this->dbSetting(self::KEY_WEB_ENABLED, true);
    }

    public function setWebEnabled(bool $enabled): void
    {
        if (! $this->hasAppSettingsTable()) {
            return;
        }

        AppSetting::query()->updateOrCreate(
            ['key' => self::KEY_WEB_ENABLED],
            ['value' => $enabled],
        );
    }

    public function isTokenManagedByEnv(): bool
    {
        return $this->envToken() !== '';
    }

    public function isTokenWeak(): bool
    {
        return $this->isEnvTokenWeak($this->envToken());
    }

    public function hasToken(): bool
    {
        if ($this->isTokenManagedByEnv()) {
            return true;
        }

        $storedHash = $this->dbSetting(self::KEY_TOKEN_HASH);

        return is_string($storedHash) && $storedHash !== '';
    }

    public function tokenPreview(): ?string
    {
        $envToken = $this->envToken();

        if ($envToken !== '') {
            return $this->resolveTokenPreview($envToken, []);
        }

        return $this->resolveTokenPreview('', $this->dbSettings([self::KEY_TOKEN_HASH, self::KEY_TOKEN_LAST4]));
    }

    public function tokenCreatedAt(): ?string
    {
        $envToken = $this->envToken();

        if ($envToken !== '') {
            return null;
        }

        return $this->resolveTokenCreatedAt('', $this->dbSettings([self::KEY_TOKEN_CREATED_AT]));
    }

    public function generateToken(): string
    {
        if ($this->isTokenManagedByEnv()) {
            throw new RuntimeException('Cannot generate a database MCP token while MCP_TOKEN is set in the environment.');
        }

        $token = 'spl_'.bin2hex(random_bytes(24));

        if (! $this->hasAppSettingsTable()) {
            throw new RuntimeException('The app_settings table is not available.');
        }

        $values = [
            self::KEY_TOKEN_HASH => hash('sha256', $token),
            self::KEY_TOKEN_LAST4 => substr($token, -4),
            self::KEY_TOKEN_CREATED_AT => CarbonImmutable::now()->toIso8601String(),
        ];

        DB::transaction(static function () use ($values): void {
            foreach ($values as $key => $value) {
                AppSetting::query()->updateOrCreate(
                    ['key' => $key],
                    ['value' => $value],
                );
            }
        });

        return $token;
    }

    public function revokeToken(): void
    {
        if ($this->isTokenManagedByEnv()) {
            throw new RuntimeException('Cannot revoke the MCP token while MCP_TOKEN is set in the environment.');
        }

        if (! $this->hasAppSettingsTable()) {
            return;
        }

        DB::transaction(static function (): void {
            AppSetting::query()
                ->whereIn('key', [
                    self::KEY_TOKEN_HASH,
                    self::KEY_TOKEN_LAST4,
                    self::KEY_TOKEN_CREATED_AT,
                ])
                ->delete();
        });
    }

    public function verifyToken(?string $candidate): bool
    {
        if ($candidate === null || $candidate === '') {
            return false;
        }

        $envToken = $this->envToken();

        if ($envToken !== '') {
            return hash_equals(hash('sha256', $envToken), hash('sha256', $candidate));
        }

        $storedHash = $this->dbSetting(self::KEY_TOKEN_HASH);

        if (! is_string($storedHash) || $storedHash === '') {
            return false;
        }

        return hash_equals($storedHash, hash('sha256', $candidate));
    }

    /**
     * Evaluate web availability and bearer authentication against at most one database snapshot.
     *
     * @return 'disabled'|'unconfigured'|'unauthorized'|'ok'
     */
    public function authenticateWebRequest(?string $candidate): string
    {
        if (! $this->isWebCeilingOpen()) {
            return 'disabled';
        }

        $envToken = $this->envToken();
        $keys = $envToken !== ''
            ? [self::KEY_WEB_ENABLED]
            : [self::KEY_WEB_ENABLED, self::KEY_TOKEN_HASH];

        $stored = $this->dbSettings($keys);
        $webDbEnabled = array_key_exists(self::KEY_WEB_ENABLED, $stored)
            ? (bool) $stored[self::KEY_WEB_ENABLED]
            : true;

        if (! $webDbEnabled) {
            return 'disabled';
        }

        if ($envToken !== '') {
            if ($candidate === null || $candidate === '') {
                return 'unauthorized';
            }

            return hash_equals(hash('sha256', $envToken), hash('sha256', $candidate))
                ? 'ok'
                : 'unauthorized';
        }

        $storedHash = $stored[self::KEY_TOKEN_HASH] ?? null;

        if (! is_string($storedHash) || $storedHash === '') {
            return 'unconfigured';
        }

        if ($candidate === null || $candidate === '') {
            return 'unauthorized';
        }

        return hash_equals($storedHash, hash('sha256', $candidate))
            ? 'ok'
            : 'unauthorized';
    }

    public function endpointUrl(): string
    {
        $configured = config('app.url', 'http://localhost');
        $baseUrl = is_string($configured) && trim($configured) !== ''
            ? rtrim(trim($configured), '/')
            : 'http://localhost';

        return $baseUrl.'/mcp';
    }

    public function rateLimitPerMinute(): int
    {
        $configured = config('splitline_mcp.rate_limit_per_minute');

        if (is_int($configured) || (is_string($configured) && is_numeric(trim($configured)))) {
            $parsed = is_int($configured) ? $configured : (int) trim($configured);

            if ($parsed > 0) {
                return max(1, $parsed);
            }
        }

        return self::DEFAULT_RATE_LIMIT_PER_MINUTE;
    }

    /**
     * @return array{
     *     enabled: bool,
     *     web_ceiling_open: bool,
     *     web_enabled: bool,
     *     locked_reason: ?string,
     *     endpoint_url: string,
     *     artisan_path: string,
     *     stdio_command: string,
     *     docker_stdio_command: string,
     *     token_managed_by_env: bool,
     *     token_is_weak: bool,
     *     has_token: bool,
     *     token_preview: ?string,
     *     token_created_at: ?string,
     *     rate_limit_per_minute: int
     * }
     */
    public function settingsPayload(): array
    {
        $enabled = $this->isEnabled();
        $webCeilingOpen = $this->isWebCeilingOpen();
        $envToken = $this->envToken();
        $tokenManagedByEnv = $envToken !== '';

        $stored = $this->dbSettings([
            self::KEY_WEB_ENABLED,
            self::KEY_TOKEN_HASH,
            self::KEY_TOKEN_LAST4,
            self::KEY_TOKEN_CREATED_AT,
        ]);

        $webDbEnabled = array_key_exists(self::KEY_WEB_ENABLED, $stored)
            ? (bool) $stored[self::KEY_WEB_ENABLED]
            : true;

        $dbHash = $stored[self::KEY_TOKEN_HASH] ?? null;
        $hasDbToken = is_string($dbHash) && $dbHash !== '';
        $hasToken = $tokenManagedByEnv || $hasDbToken;

        $lockedReason = null;

        if (! $enabled) {
            $lockedReason = 'MCP_ENABLED=false';
        } elseif (! $webCeilingOpen) {
            $lockedReason = 'MCP_WEB_ENABLED=false';
        }

        return [
            'enabled' => $enabled,
            'web_ceiling_open' => $webCeilingOpen,
            'web_enabled' => $webCeilingOpen && $webDbEnabled,
            'locked_reason' => $lockedReason,
            'endpoint_url' => $this->endpointUrl(),
            'artisan_path' => base_path('artisan'),
            'stdio_command' => self::STDIO_COMMAND,
            'docker_stdio_command' => self::DOCKER_STDIO_COMMAND,
            'token_managed_by_env' => $tokenManagedByEnv,
            'token_is_weak' => $this->isEnvTokenWeak($envToken),
            'has_token' => $hasToken,
            'token_preview' => $this->resolveTokenPreview($envToken, $stored),
            'token_created_at' => $this->resolveTokenCreatedAt($envToken, $stored),
            'rate_limit_per_minute' => $this->rateLimitPerMinute(),
        ];
    }

    private function isEnvTokenWeak(string $envToken): bool
    {
        return $envToken !== '' && strlen($envToken) < self::MIN_RECOMMENDED_TOKEN_LENGTH;
    }

    /**
     * @param  array<string, mixed>  $stored
     */
    private function resolveTokenPreview(string $envToken, array $stored): ?string
    {
        if ($envToken !== '') {
            return $this->isEnvTokenWeak($envToken)
                ? '••••'
                : '••••'.substr($envToken, -4);
        }

        $hash = $stored[self::KEY_TOKEN_HASH] ?? null;

        if (! is_string($hash) || $hash === '') {
            return null;
        }

        $last4 = $stored[self::KEY_TOKEN_LAST4] ?? null;

        if (is_string($last4) && $last4 !== '') {
            return 'spl_••••'.$last4;
        }

        return 'spl_••••';
    }

    /**
     * @param  array<string, mixed>  $stored
     */
    private function resolveTokenCreatedAt(string $envToken, array $stored): ?string
    {
        if ($envToken !== '') {
            return null;
        }

        $createdAt = $stored[self::KEY_TOKEN_CREATED_AT] ?? null;

        return is_string($createdAt) && $createdAt !== '' ? $createdAt : null;
    }

    private function envToken(): string
    {
        $configured = config('splitline_mcp.token');

        return is_string($configured) ? trim($configured) : '';
    }

    private function dbSetting(string $key, mixed $default = null): mixed
    {
        $values = $this->dbSettings([$key]);

        if (! array_key_exists($key, $values)) {
            return $default;
        }

        return $values[$key];
    }

    /**
     * @param  list<string>  $keys
     * @return array<string, mixed>
     */
    private function dbSettings(array $keys): array
    {
        if ($keys === [] || ! $this->hasAppSettingsTable()) {
            return [];
        }

        /** @var array<string, mixed> $rows */
        $rows = AppSetting::query()
            ->whereIn('key', $keys)
            ->get(['key', 'value'])
            ->mapWithKeys(static fn (AppSetting $setting): array => [$setting->key => $setting->value])
            ->all();

        return $rows;
    }

    private function hasAppSettingsTable(): bool
    {
        if (self::$hasAppSettingsTable) {
            return true;
        }

        if (Schema::hasTable('app_settings')) {
            self::$hasAppSettingsTable = true;

            return true;
        }

        return false;
    }
}

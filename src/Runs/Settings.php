<?php

namespace Agroezinger\BackupWebdav\Runs;

use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Settings that can be changed at runtime (e.g. from an admin page): a stored value wins over config/backup-webdav.php.
 * Credentials are deliberately not among them, they stay in the .env.
 */
final class Settings
{
    /** key => config key */
    private const KEYS = [
        'upload_enabled' => 'backup-webdav.upload_enabled',
        'delete_local_after_upload' => 'backup-webdav.delete_local_after_upload',
        'keep_local' => 'backup-webdav.keep_local',
        'stale_alert_enabled' => 'backup-webdav.stale_alert.enabled',
        'stale_alert_hours' => 'backup-webdav.stale_alert.hours',
    ];

    public function uploadEnabled(): bool
    {
        return (bool) $this->get('upload_enabled');
    }

    public function deleteLocalAfterUpload(): bool
    {
        return (bool) $this->get('delete_local_after_upload');
    }

    /** Number of archives kept locally, null = all. */
    public function keepLocal(): ?int
    {
        $value = $this->get('keep_local');

        return is_numeric($value) && (int) $value > 0 ? (int) $value : null;
    }

    public function staleAlertEnabled(): bool
    {
        return (bool) $this->get('stale_alert_enabled');
    }

    public function staleAlertHours(): int
    {
        return max(1, (int) $this->get('stale_alert_hours'));
    }

    public function get(string $key): mixed
    {
        $configKey = self::KEYS[$key] ?? throw new InvalidArgumentException("Unknown backup setting [{$key}].");
        $stored = DB::table('backup_webdav_settings')->where('key', $key)->first();

        return $stored === null ? config($configKey) : json_decode((string) $stored->value, true);
    }

    /** @return array<string, mixed> */
    public function all(): array
    {
        return array_map(fn (string $key) => $this->get($key), array_combine(array_keys(self::KEYS), array_keys(self::KEYS)));
    }

    /**
     * Store several values. One that equals the config is not stored, so later changes of the config still apply.
     *
     * @param  array<string, mixed>  $values
     */
    public function save(array $values): void
    {
        foreach ($values as $key => $value) {
            isset(self::KEYS[$key]) && $value == config(self::KEYS[$key]) ? $this->forget($key) : $this->set($key, $value);
        }
    }

    public function set(string $key, mixed $value): void
    {
        if (! isset(self::KEYS[$key])) {
            throw new InvalidArgumentException("Unknown backup setting [{$key}].");
        }

        DB::table('backup_webdav_settings')->updateOrInsert(
            ['key' => $key],
            ['value' => json_encode($value), 'updated_at' => now()],
        );
    }

    /** Back to the config value. */
    public function forget(string $key): void
    {
        DB::table('backup_webdav_settings')->where('key', $key)->delete();
    }
}

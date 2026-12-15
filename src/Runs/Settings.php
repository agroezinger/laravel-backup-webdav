<?php

namespace Agroezinger\BackupWebdav\Runs;

use Agroezinger\BackupWebdav\Enums\RotationTier;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Settings that can be changed at runtime (e.g. from an admin page): a stored value wins over config/backup-webdav.php.
 *
 * The WebDAV password is stored encrypted and is only valid in the environment (APP_ENV) it was saved in: a copy of the
 * production database on another machine must not upload to, or delete from, the production backups.
 */
final class Settings
{
    /** key => config key */
    private const KEYS = [
        'webdav_url' => 'backup-webdav.webdav.url',
        'webdav_username' => 'backup-webdav.webdav.username',
        'webdav_password' => 'backup-webdav.webdav.password',
        'webdav_directory' => 'backup-webdav.webdav.directory',
        'webdav_chunk_mb' => 'backup-webdav.webdav.chunk_mb',
        'schedule_enabled' => 'backup-webdav.schedule.enabled',
        'schedule_at' => 'backup-webdav.schedule.at',
        'process_max_minutes' => 'backup-webdav.process.max_minutes',
        'notify_mail' => 'backup-webdav.notify_mail',
        'upload_enabled' => 'backup-webdav.upload_enabled',
        'delete_local_after_upload' => 'backup-webdav.delete_local_after_upload',
        'keep_local' => 'backup-webdav.keep_local',
        'stale_alert_enabled' => 'backup-webdav.stale_alert.enabled',
        'stale_alert_hours' => 'backup-webdav.stale_alert.hours',
        'rotation_enabled' => 'backup-webdav.rotation.enabled',
        'rotation_daily' => 'backup-webdav.rotation.daily',
        'rotation_weekly' => 'backup-webdav.rotation.weekly',
        'rotation_monthly' => 'backup-webdav.rotation.monthly',
        'rotation_quarterly' => 'backup-webdav.rotation.quarterly',
        'rotation_yearly' => 'backup-webdav.rotation.yearly',
    ];

    private const PASSWORD = 'webdav_password';

    /**
     * Connection for WebdavUploader. Without a usable password there is no URL either, so nothing is uploaded.
     *
     * @return array<string, mixed>
     */
    public function webdav(): array
    {
        $config = (array) config('backup-webdav.webdav');
        foreach (['url', 'username', 'password', 'directory', 'chunk_mb'] as $key) {
            $config[$key] = $this->get("webdav_{$key}");
        }
        $config['chunk_mb'] = max(1, (int) $config['chunk_mb']);

        return $this->passwordIsUnusable() ? [...$config, 'url' => null] : $config;
    }

    public function hasPassword(): bool
    {
        return filled($this->get(self::PASSWORD));
    }

    /** Saved in another environment, or with another APP_KEY. */
    public function passwordIsUnusable(): bool
    {
        return $this->stored(self::PASSWORD) !== null && ! $this->hasPassword();
    }

    public function scheduleEnabled(): bool
    {
        return (bool) $this->get('schedule_enabled');
    }

    public function scheduleAt(): string
    {
        return (string) ($this->get('schedule_at') ?: '02:00');
    }

    /** Minutes after which a process hands over to the next one, null = no limit. */
    public function processMaxMinutes(): ?float
    {
        $minutes = $this->get('process_max_minutes');

        return is_numeric($minutes) && $minutes > 0 ? (float) $minutes : null;
    }

    public function notifyMail(): ?string
    {
        return $this->get('notify_mail') ?: config('backup.notifications.mail.to');
    }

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

    public function rotationEnabled(): bool
    {
        return (bool) $this->get('rotation_enabled');
    }

    /** @return array<string, int> tier => backups kept on the WebDAV server, 0 = tier not used */
    public function rotationKeep(): array
    {
        $keep = [];
        foreach (RotationTier::cases() as $tier) {
            $keep[$tier->value] = max(0, (int) $this->get("rotation_{$tier->value}"));
        }

        return $keep;
    }

    public function get(string $key): mixed
    {
        $configKey = self::KEYS[$key] ?? throw new InvalidArgumentException("Unknown backup setting [{$key}].");
        $stored = $this->stored($key);

        return match (true) {
            $stored === null => config($configKey),
            $key === self::PASSWORD => $this->decrypt($stored[0]),
            default => $stored[0],
        };
    }

    /** @return array<string, mixed> everything except the password */
    public function all(): array
    {
        $keys = array_diff(array_keys(self::KEYS), [self::PASSWORD]);

        return array_map(fn (string $key) => $this->get($key), array_combine($keys, $keys));
    }

    /** @return array{0: mixed}|null null = nothing stored, also while there is no database or table (yet) */
    private function stored(string $key): ?array
    {
        try {
            $row = DB::table('backup_webdav_settings')->where('key', $key)->first();
        } catch (QueryException) {
            return null;
        }

        return $row === null ? null : [json_decode((string) $row->value, true)];
    }

    private function decrypt(mixed $value): ?string
    {
        if (! is_array($value) || ($value['env'] ?? null) !== config('app.env')) {
            return null;
        }

        try {
            return Crypt::decryptString((string) ($value['secret'] ?? ''));
        } catch (DecryptException) {
            return null;
        }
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

        if ($key === self::PASSWORD) {
            $value = ['env' => config('app.env'), 'secret' => Crypt::encryptString((string) $value)];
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

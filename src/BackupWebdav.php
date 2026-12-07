<?php

namespace Agroezinger\BackupWebdav;

use Agroezinger\BackupWebdav\Scheduling\DailyCatchUp;
use Closure;
use Illuminate\Support\Facades\Gate;

final class BackupWebdav
{
    /** Cache key of the package's own backup schedule (see DailyCatchUp). */
    public const BACKUP_TASK = 'backup-run';

    /**
     * Define the `create-backup`, `download-backup` and `delete-backup` gates, e.g. for
     * shuvroroy/filament-spatie-laravel-backup:  BackupWebdav::authorizeUsing(fn ($user) => $user->is_admin);
     *
     * @param  Closure(mixed): bool  $callback
     */
    public static function authorizeUsing(Closure $callback): void
    {
        foreach (['create-backup', 'download-backup', 'delete-backup'] as $ability) {
            Gate::define($ability, $callback);
        }
    }

    /** The daily backup task as configured (for "next backup" displays). */
    public static function backupTask(): DailyCatchUp
    {
        return DailyCatchUp::make(
            self::BACKUP_TASK,
            (string) config('backup-webdav.schedule.at', '02:00'),
            config('backup-webdav.schedule.timezone'),
        );
    }
}

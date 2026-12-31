<?php

namespace Agroezinger\BackupWebdav;

use Agroezinger\BackupWebdav\Enums\BackupType;
use Agroezinger\BackupWebdav\Enums\RunStatus;
use Agroezinger\BackupWebdav\Enums\RunTrigger;
use Agroezinger\BackupWebdav\Models\BackupRun;
use Agroezinger\BackupWebdav\Rotation\Protection;
use Agroezinger\BackupWebdav\Runs\Settings;
use Agroezinger\BackupWebdav\Scheduling\DailyCatchUp;
use Carbon\CarbonImmutable;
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
            app(Settings::class)->scheduleAt(),
            config('backup-webdav.schedule.timezone'),
        );
    }

    /** Next scheduled backup, in the past when it is due but has not started yet; null without a schedule. */
    public static function nextRun(): ?CarbonImmutable
    {
        if (! app(Settings::class)->scheduleEnabled()) {
            return null;
        }

        $task = self::backupTask();
        if (config('backup-webdav.schedule.mode') === 'url-cron') {
            return $task->nextRun();
        }

        $now = CarbonImmutable::now($task->timezone());
        $today = $now->setTimeFromTimeString($task->at);

        return $today->lte($now) ? $today->addDay() : $today;
    }

    /**
     * Request a backup; `backup-webdav:process` runs it within a minute. Returns the waiting run if the same
     * type is already requested, with the new comment and protection if given.
     *
     * @param  string|null  $comment  shown in the history and put into the zip as README-BACKUP.txt
     * @param  Protection|null  $protection  keep it out of the rotation: Protection::forever() or Protection::days(30)
     */
    public static function request(BackupType $type = BackupType::Full, RunTrigger $trigger = RunTrigger::Manual, ?string $by = null, ?string $comment = null, ?Protection $protection = null): BackupRun
    {
        $comment = mb_substr(trim((string) $comment), 0, 255) ?: null;

        $waiting = BackupRun::query()->where('status', RunStatus::Requested)->where('type', $type)->first();
        if ($waiting !== null) {
            $waiting->update(array_filter(['comment' => $comment, 'protection' => $protection?->value()]));

            return $waiting;
        }

        return BackupRun::create([
            'trigger' => $trigger, 'type' => $type, 'status' => RunStatus::Requested, 'triggered_by' => $by, 'comment' => $comment,
            'protection' => $protection?->value(),
        ]);
    }
}

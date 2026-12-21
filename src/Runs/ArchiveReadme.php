<?php

namespace Agroezinger\BackupWebdav\Runs;

use Agroezinger\BackupWebdav\Models\BackupRun;
use Illuminate\Support\Carbon;
use Spatie\Backup\Tasks\Backup\Manifest;

/**
 * Puts a text file with the comment of a backup into its zip, so the reason for it travels with the archive, also to
 * the WebDAV server and into a restore long after the history is gone.
 */
final class ArchiveReadme
{
    public const FILENAME = 'README-BACKUP.txt';

    /** Next to the manifest, i.e. in spatie's temporary directory: it is zipped as README-BACKUP.txt at the top. */
    public static function addTo(Manifest $manifest, BackupRun $run): void
    {
        if ($run->comment === null || $run->comment === '') {
            return;
        }

        $path = dirname($manifest->path()).DIRECTORY_SEPARATOR.self::FILENAME;
        file_put_contents($path, self::text($run));
        $manifest->addFiles([$path]);
    }

    public static function text(BackupRun $run): string
    {
        $line = fn (string $key, ?string $value) => $value === null || $value === ''
            ? null : __("backup-webdav::messages.readme.{$key}").': '.$value;

        $time = Carbon::instance($run->started_at ?? $run->created_at ?? now())
            ->timezone(config('backup-webdav.schedule.timezone') ?: config('app.timezone'))
            ->format('Y-m-d H:i T');

        $lines = array_filter([
            $line('app', (string) config('backup.backup.name')),
            $line('type', __("backup-webdav::filament.type.{$run->type->value}")),
            $line('created', $time),
            $line('by', $run->triggered_by ?? __("backup-webdav::filament.trigger.{$run->trigger->value}")),
        ]);

        return implode(PHP_EOL, [
            ...$lines,
            '',
            __('backup-webdav::messages.readme.comment').':',
            $run->comment,
            '',
        ]);
    }
}

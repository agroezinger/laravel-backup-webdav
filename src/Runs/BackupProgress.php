<?php

namespace Agroezinger\BackupWebdav\Runs;

use Agroezinger\BackupWebdav\Enums\RunStatus;
use Agroezinger\BackupWebdav\Models\BackupRun;

/** What an active run has done so far, measured from outside (files on disk, uploaded parts). */
final readonly class BackupProgress
{
    private function __construct(
        /** Bytes written or uploaded in the current phase, null = unknown. */
        public ?int $bytes,
        /** 0–100, null = unknown. */
        public ?int $percent,
        /** The percentage is compared with the last backup of the same type. */
        public bool $estimated,
    ) {}

    public static function of(BackupRun $run): self
    {
        return match ($run->status) {
            RunStatus::Dumping => new self(self::sizeOf('db-dumps/*'), null, false),
            RunStatus::Zipping => self::zipping($run),
            RunStatus::UploadPending, RunStatus::Uploading => self::uploading($run),
            default => new self(null, null, false),
        };
    }

    /** Where spatie/laravel-backup builds the archive. */
    public static function temporaryDirectory(): string
    {
        return rtrim((string) (config('backup.backup.temporary_directory') ?? storage_path('app/backup-temp')), '/').'/temp';
    }

    private static function zipping(BackupRun $run): self
    {
        // libzip writes to name.zip.XXXXXX until the archive is closed
        $bytes = self::sizeOf('*.zip*');
        $last = (int) BackupRun::query()->where('type', $run->type)->where('id', '<', $run->id)
            ->whereNotNull('size_bytes')->latest('id')->value('size_bytes');

        return new self($bytes, $last > 0 ? min(99, intdiv($bytes * 100, $last)) : null, true);
    }

    private static function uploading(BackupRun $run): self
    {
        if (! $run->parts_total) {
            return new self(0, 0, false);
        }

        return new self(
            min($run->parts_done * $run->chunk_bytes, $run->size_bytes),
            intdiv($run->parts_done * 100, $run->parts_total),
            false,
        );
    }

    private static function sizeOf(string $pattern): int
    {
        clearstatcache();

        return (int) array_sum(array_map(
            fn (string $file) => (int) @filesize($file),
            glob(self::temporaryDirectory().'/'.$pattern) ?: [],
        ));
    }
}

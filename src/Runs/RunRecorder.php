<?php

namespace Agroezinger\BackupWebdav\Runs;

use Agroezinger\BackupWebdav\Enums\BackupType;
use Agroezinger\BackupWebdav\Enums\RunStatus;
use Agroezinger\BackupWebdav\Enums\RunTrigger;
use Agroezinger\BackupWebdav\Models\BackupRun;
use Illuminate\Console\Events\CommandFinished;
use Illuminate\Console\Events\CommandStarting;
use Illuminate\Support\Str;
use RuntimeException;
use Spatie\Backup\BackupDestination\BackupDestination;
use Spatie\Backup\Events\BackupHasFailed;
use Spatie\Backup\Events\BackupWasSuccessful;
use Spatie\Backup\Tasks\Backup\Manifest;
use Throwable;

/**
 * Follows `backup:run` through its events and writes the progress to the current run. Also records backups started
 * directly (SSH, the app's own schedule); those upload right away in the same process.
 *
 * Recording errors are reported but never break the backup itself.
 */
final class RunRecorder
{
    private ?BackupRun $run = null;

    private bool $uploadsItself = true;

    public function __construct(
        private readonly ProcessLock $lock,
        private readonly RunUploader $uploader,
    ) {}

    /** The caller holds the lock and takes care of the upload (RunProcessor). */
    public function follow(BackupRun $run): void
    {
        $this->run = $run;
        $this->uploadsItself = false;
    }

    public function stop(): void
    {
        $this->run = null;
        $this->uploadsItself = true;
    }

    public function commandStarting(CommandStarting $event): void
    {
        if ($event->command !== 'backup:run' || $this->run !== null) {
            return;
        }

        // Two backups would empty each other's temporary directory
        if (! $this->acquireLock()) {
            throw new RuntimeException(__('backup-webdav::messages.already_running'));
        }

        $this->guard(fn () => $this->startConsoleRun(match (true) {
            $this->hasFlag($event, '--only-db') => BackupType::Database,
            $this->hasFlag($event, '--only-files') => BackupType::Files,
            default => BackupType::Full,
        }));
    }

    /** Artisan::call('backup:run', ['--only-db' => false]) has the option, but does not mean it. */
    private function hasFlag(CommandStarting $event, string $option): bool
    {
        return $event->input->hasParameterOption($option, true)
            && $event->input->getParameterOption($option, null, true) !== false;
    }

    public function commandFinished(CommandFinished $event): void
    {
        if ($event->command !== 'backup:run' || ! $this->uploadsItself || ! $this->lock->isHeldHere()) {
            return;
        }

        $this->guard(function () use ($event) {
            if ($this->run?->status->isCreating()) {
                $this->run->finishWith(RunStatus::Failed, "backup:run ended with exit code {$event->exitCode}.");
            }
        });
        $this->stop();
        $this->lock->release();
    }

    public function phase(RunStatus $status): void
    {
        $this->guard(function () use ($status) {
            $run = $this->run ?? $this->startConsoleRun(BackupType::Full);
            if ($run->status !== $status) { // several databases = several events
                $run->enter($status);
            }
        });
    }

    /** Only runs with a comment get one; backups started directly have none. */
    public function addReadme(Manifest $manifest): void
    {
        $this->guard(function () use ($manifest) {
            if ($this->run !== null) {
                ArchiveReadme::addTo($manifest, $this->run);
            }
        });
    }

    public function stored(BackupWasSuccessful $event): void
    {
        $this->guard(function () use ($event) {
            $run = $this->run ?? $this->startConsoleRun(BackupType::Full);
            if ($run->path !== null) {
                return; // several destination disks: the first one is uploaded
            }

            $backup = BackupDestination::create($event->diskName, $event->backupName)->newestBackup();
            if ($backup === null) {
                return;
            }

            $run->enter(RunStatus::UploadPending);
            $run->update([
                'disk' => $event->diskName,
                'path' => $backup->path(),
                'size_bytes' => (int) $backup->sizeInBytes(),
                'remote_name' => self::remoteName($run->type, $event->backupName, basename($backup->path())),
            ]);

            if ($this->uploadsItself) {
                $this->uploader->finish($run);
            }
        });
    }

    public function failed(BackupHasFailed $event): void
    {
        $this->guard(function () use ($event) {
            $run = $this->run ?? $this->startConsoleRun(BackupType::Full);
            if ($run->path === null && ! $run->status->isFinished()) { // else only one of several disks failed
                $run->finishWith(RunStatus::Failed, $event->exception->getMessage());
            }
        });
    }

    /**
     * Prefixed with the backup name so parts of several apps stay apart, and with the type unless the file name has it
     * (RunProcessor): the rotation must not take a database backup for a full one.
     */
    private static function remoteName(BackupType $type, string $backupName, string $fileName): string
    {
        // shuvroroy/filament-spatie-laravel-backup names them only-db-… and only-files-…
        $fileName = (string) preg_replace('/only-(db|files)-(?=\d{4}-)/', '', $fileName);
        $prefix = $type === BackupType::Full || str_contains($fileName, $type->value.'-') ? '' : $type->value.'-';

        return Str::slug($backupName).'-'.$prefix.$fileName;
    }

    private function startConsoleRun(BackupType $type): BackupRun
    {
        $this->run = BackupRun::create([
            'trigger' => RunTrigger::Console, 'type' => $type, 'status' => RunStatus::Requested, 'started_at' => now(),
        ]);
        $this->run->enter(RunStatus::Preparing);

        return $this->run;
    }

    /** RunProcessor::hasWork() takes the lock for an instant to probe it, so try more than once. */
    private function acquireLock(): bool
    {
        for ($try = 0; $try < 5; $try++) {
            if ($this->lock->acquire()) {
                return true;
            }
            usleep(100_000);
        }

        return false;
    }

    private function guard(callable $callback): void
    {
        try {
            $callback();
        } catch (Throwable $e) {
            report($e);
        }
    }
}

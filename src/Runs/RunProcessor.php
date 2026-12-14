<?php

namespace Agroezinger\BackupWebdav\Runs;

use Agroezinger\BackupWebdav\Enums\BackupType;
use Agroezinger\BackupWebdav\Enums\RunStatus;
use Agroezinger\BackupWebdav\Models\BackupRun;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Throwable;

/** Does everything that is due, called every minute via `backup-webdav:process`. */
final class RunProcessor
{
    public function __construct(
        private readonly ProcessLock $lock,
        private readonly RunRecorder $recorder,
        private readonly RunUploader $uploader,
        private readonly Notifier $notifier,
    ) {}

    /** Cheap check for the scheduler, so a process is only started when needed. */
    public function hasWork(): bool
    {
        try {
            $work = BackupRun::query()
                ->where('status', RunStatus::Requested)
                ->orWhere(fn ($q) => $q->creating())
                ->orWhere(fn ($q) => $q->uploadDue())
                ->exists();

            return $work && ! $this->lock->isBusy();
        } catch (Throwable $e) {
            Log::warning('Backup: cannot check for due backups', ['error' => $e->getMessage()]); // e.g. not migrated yet

            return false;
        }
    }

    /** @return bool false = another process is working on a backup */
    public function process(): bool
    {
        if (! $this->lock->acquire()) {
            return false;
        }

        try {
            // We hold the lock: whatever still looks active belongs to a process that died
            BackupRun::query()->creating()->orderBy('id')->get()->each(fn (BackupRun $run) => $this->abort($run));
            BackupRun::query()->where('status', RunStatus::Uploading)->orderBy('id')->get()
                ->each(fn (BackupRun $run) => $this->uploader->interrupted($run));

            $uploads = BackupRun::query()->uploadDue()->orderBy('id')->get();
            $requests = BackupRun::query()->where('status', RunStatus::Requested)->orderBy('id')->get();

            $limit = $this->limit();
            $this->uploader->stopAfter($limit);
            if ($limit !== null) {
                // One task per process, so that each has the whole time; the next minute takes the next one
                $uploads = $uploads->take(1);
                $requests = $uploads->isEmpty() ? $requests->take(1) : $requests->take(0);
            }

            $uploads->each(fn (BackupRun $run) => $this->uploader->finish($run));
            $requests->each(fn (BackupRun $run) => $this->create($run));
        } finally {
            $this->lock->release();
        }

        return true;
    }

    private function create(BackupRun $run): void
    {
        $prefix = $run->type === BackupType::Full ? '' : $run->type->value.'-';
        $run->update(['started_at' => now(), 'filename' => $prefix.now()->format('Y-m-d-H-i-s').'.zip']);
        $run->enter(RunStatus::Preparing);
        $this->recorder->follow($run);

        try {
            $exitCode = Artisan::call('backup:run', [...$run->type->commandOptions(), '--filename' => $run->filename]);
            if ($run->status->isCreating()) {
                $run->finishWith(RunStatus::Failed, "backup:run ended with exit code {$exitCode}.");
            }
        } catch (Throwable $e) {
            report($e);
            if ($run->status->isCreating()) {
                $run->finishWith(RunStatus::Failed, $e->getMessage());
                $this->notifier->send('backup_failed', ['error' => $e->getMessage()]); // spatie only mails exceptions it catches
            }
        } finally {
            $this->recorder->stop();
        }

        if ($run->status === RunStatus::UploadPending && ($this->limit() === null || ! $this->uploader->isActive())) {
            $this->uploader->finish($run);
        }
    }

    private function limit(): ?float
    {
        $minutes = config('backup-webdav.process.max_minutes');

        return is_numeric($minutes) && $minutes > 0 ? (float) $minutes : null;
    }

    private function abort(BackupRun $run): void
    {
        $phase = $run->status;
        $run->finishWith(RunStatus::Aborted, __('backup-webdav::messages.process_died'));
        Log::error('Backup aborted: its process ended unexpectedly', ['run' => $run->id, 'phase' => $phase->value]);

        try {
            $this->removeLeftovers($run, $phase);
        } catch (Throwable $e) {
            report($e);
        }

        $this->notifier->send('aborted', [
            'phase' => __("backup-webdav::messages.phases.{$phase->value}"),
            'started' => (string) $run->started_at?->format('Y-m-d H:i'),
        ]);
    }

    /** Unfinished files of the dead process can be as big as the whole backup. */
    private function removeLeftovers(BackupRun $run, RunStatus $phase): void
    {
        File::deleteDirectory(BackupProgress::temporaryDirectory());

        if ($phase === RunStatus::Storing && $run->filename !== null) {
            $path = config('backup.backup.name').'/'.config('backup.backup.destination.filename_prefix').$run->filename;
            foreach ((array) config('backup.backup.destination.disks') as $disk) {
                Storage::disk($disk)->delete($path);
            }
        }
    }
}

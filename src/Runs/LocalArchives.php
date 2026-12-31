<?php

namespace Agroezinger\BackupWebdav\Runs;

use Agroezinger\BackupWebdav\Enums\RunStatus;
use Agroezinger\BackupWebdav\Models\BackupRun;
use Illuminate\Support\Facades\Storage;

/** Archives on the server itself: existence, deletion and the keep_local limit. */
final class LocalArchives
{
    public function __construct(private readonly Settings $settings) {}

    public function exists(BackupRun $run): bool
    {
        return $run->hasLocalArchive() && Storage::disk($run->disk)->exists($run->path);
    }

    public function delete(BackupRun $run): void
    {
        $disk = Storage::disk($run->disk);
        $disk->delete($run->path);

        if (! $disk->exists($run->path)) {
            $run->update(['local_deleted_at' => now()]);
        }
    }

    /** Called after a new archive exists, so the newest one is never at risk. Waiting uploads are not touched. */
    public function prune(): void
    {
        $keep = $this->settings->keepLocal();

        if ($keep !== null) {
            BackupRun::query()
                ->whereIn('status', [RunStatus::Completed, RunStatus::Failed])
                ->whereNotNull('path')->whereNull('local_deleted_at')
                ->orderByDesc('id')->get()
                ->reject(fn (BackupRun $run) => $run->isProtected()) // extra, they do not count
                ->slice($keep)
                ->each(fn (BackupRun $run) => $this->delete($run));
        }

        $days = (int) config('backup-webdav.history_days');
        if ($days > 0) {
            BackupRun::query()
                ->whereIn('status', [RunStatus::Completed, RunStatus::Failed, RunStatus::Aborted])
                ->where(fn ($q) => $q->whereNull('path')->orWhereNotNull('local_deleted_at'))
                // Still on the WebDAV server and protected, or about to be moved
                ->where(fn ($q) => $q->whereNull('protection')->orWhereNull('uploaded_at')->orWhereNotNull('remote_deleted_at'))
                ->where('created_at', '<', now()->subDays($days))
                ->delete();
        }
    }
}

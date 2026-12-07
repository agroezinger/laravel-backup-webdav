<?php

namespace Agroezinger\BackupWebdav\Listeners;

use Agroezinger\BackupWebdav\WebdavUploader;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Spatie\Backup\BackupDestination\BackupDestination;
use Spatie\Backup\Events\BackupWasSuccessful;
use Throwable;

/**
 * After every successful backup, upload a copy of the newest archive via WebDAV. Runs in the same CLI process as
 * `backup:run` (scheduler or queue) – no web timeouts. On failure the archive stays local, the error is logged and
 * mailed.
 */
class UploadBackupToWebdav
{
    public function handle(BackupWasSuccessful $event): void
    {
        $uploader = WebdavUploader::fromConfig();
        if (! $uploader->isConfigured()) {
            return;
        }

        $backup = BackupDestination::create($event->diskName, $event->backupName)->newestBackup();
        if ($backup === null) {
            return;
        }

        try {
            // Flat in the target directory; prefixed with the backup name so parts of several apps stay apart.
            $name = Str::slug($event->backupName).'-'.basename($backup->path());
            $parts = $uploader->upload($backup->stream(), $name);

            if (config('backup-webdav.delete_local_after_upload')) {
                $backup->delete();
            }

            Log::info('Backup uploaded via WebDAV', ['backup' => $backup->path(), 'parts' => count($parts)]);
        } catch (Throwable $e) {
            Log::error('Backup: WebDAV upload failed', ['backup' => $backup->path(), 'error' => $e->getMessage()]);
            $this->notify($backup->path(), $e->getMessage());
        }
    }

    private function notify(string $path, string $error): void
    {
        $to = config('backup-webdav.notify_mail') ?: config('backup.notifications.mail.to');
        if (blank($to)) {
            return;
        }

        Mail::raw(
            __('backup-webdav::messages.upload_failed.body', ['path' => $path, 'error' => $error]),
            fn ($message) => $message->to($to)->subject(__('backup-webdav::messages.upload_failed.subject', ['app' => config('app.name')])),
        );
    }
}

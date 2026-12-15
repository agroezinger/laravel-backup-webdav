<?php

namespace Agroezinger\BackupWebdav\Runs;

use Agroezinger\BackupWebdav\Enums\RunStatus;
use Agroezinger\BackupWebdav\Models\BackupRun;
use Agroezinger\BackupWebdav\Rotation\RemoteRotation;
use Agroezinger\BackupWebdav\WebdavUploader;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Throwable;

/**
 * Brings the archive of a run to the WebDAV server. Every uploaded part is recorded, so after an error or a killed
 * process the upload continues at the first missing part. The local archive is deleted only after the size of every
 * part was checked on the server.
 */
final class RunUploader
{
    /** Timestamp at which the current process should stop, see stopAfter(). */
    private ?float $stopAt = null;

    public function __construct(
        private readonly Settings $settings,
        private readonly LocalArchives $archives,
        private readonly Notifier $notifier,
        private readonly RemoteRotation $rotation,
    ) {}

    /** Is there anywhere to upload to? */
    public function isActive(): bool
    {
        return $this->settings->uploadEnabled() && WebdavUploader::fromConfig()->isConfigured();
    }

    /** Leave the remaining parts to the next process when the time is up. */
    public function stopAfter(?float $minutes): void
    {
        $this->stopAt = $minutes === null ? null : microtime(true) + $minutes * 60;
    }

    /** Upload the archive (or just complete the run when uploads are off). Never throws. */
    public function finish(BackupRun $run): void
    {
        if (! $this->isActive()) {
            $this->complete($run, uploaded: false);

            return;
        }

        try {
            if ($this->upload($run)) {
                $this->complete($run, uploaded: true);
            } else {
                $run->update(['status' => RunStatus::UploadPending, 'next_attempt_at' => null]); // not a failed attempt
            }
        } catch (Throwable $e) {
            $this->attemptFailed($run, $e->getMessage());
        }
    }

    /** The uploading process died. Counts as a failed attempt, but goes on without a pause. */
    public function interrupted(BackupRun $run): void
    {
        $this->attemptFailed($run, __('backup-webdav::messages.upload_interrupted'), pause: false);
    }

    /** Start over after a final failure, continuing at the first missing part. */
    public function retry(BackupRun $run): void
    {
        if ($run->status !== RunStatus::Failed || ! $this->archives->exists($run)) {
            throw new RuntimeException('There is no local archive left to upload.');
        }

        $run->update([
            'status' => RunStatus::UploadPending, 'failed_phase' => null, 'error' => null,
            'finished_at' => null, 'upload_attempts' => 0, 'next_attempt_at' => null,
        ]);
    }

    /** @return bool false = out of time, parts are left */
    private function upload(BackupRun $run): bool
    {
        if (! $this->archives->exists($run)) {
            throw new RuntimeException("The local archive {$run->path} no longer exists.");
        }

        $uploader = WebdavUploader::fromConfig();
        // Fixed per run: a changed chunk size must not mix with parts that are already uploaded
        $chunk = $run->chunk_bytes ?? $uploader->chunkBytes();
        $run->update([
            'chunk_bytes' => $chunk,
            'parts_total' => max(1, (int) ceil($run->size_bytes / $chunk)),
        ]);
        if ($run->status !== RunStatus::Uploading) {
            $run->enter(RunStatus::Uploading);
        }

        $directory = $uploader->directory();
        $uploader->ensureDirectory($directory);

        $slowest = null; // seconds; at least one part per process, so there is always progress
        while ($run->parts_done < $run->parts_total) {
            if ($slowest !== null && $this->stopAt !== null && microtime(true) + $slowest > $this->stopAt) {
                return false;
            }

            $start = microtime(true);
            $part = $run->parts_done + 1;
            $uploader->put($directory, WebdavUploader::partName($run->remote_name, $part), $this->readPart($run, $part));
            $run->update(['parts_done' => $part, 'upload_attempts' => 0, 'error' => null]);
            $slowest = max($slowest ?? 0, microtime(true) - $start);
        }

        for ($part = 1; $part <= $run->parts_total; $part++) {
            $this->verifyPart($uploader, $directory, $run, $part);
        }

        return true;
    }

    private function verifyPart(WebdavUploader $uploader, string $directory, BackupRun $run, int $part): void
    {
        $name = WebdavUploader::partName($run->remote_name, $part);
        $expected = $this->partSize($run, $part);
        $size = $uploader->size($directory, $name);

        if ($size !== null && $size !== $expected) {
            $uploader->put($directory, $name, $this->readPart($run, $part));
            $size = $uploader->size($directory, $name);
        }

        // null: the server does not report sizes; the PUT was confirmed, more is not possible
        if ($size !== null && $size !== $expected) {
            throw new RuntimeException("WebDAV: {$name} is incomplete on the server ({$size} of {$expected} bytes)");
        }
    }

    private function partSize(BackupRun $run, int $part): int
    {
        return (int) min($run->chunk_bytes, $run->size_bytes - ($part - 1) * $run->chunk_bytes);
    }

    private function readPart(BackupRun $run, int $part): string
    {
        $stream = Storage::disk($run->disk)->readStream($run->path);
        if (! is_resource($stream)) {
            throw new RuntimeException("The local archive {$run->path} could not be read.");
        }

        try {
            $offset = ($part - 1) * $run->chunk_bytes;
            if ($offset > 0 && @fseek($stream, $offset) !== 0) {
                // Remote disks (S3, …) are not seekable
                for ($skip = $offset; $skip > 0 && ! feof($stream); $skip -= strlen((string) $skipped)) {
                    $skipped = fread($stream, (int) min(8 * 1024 * 1024, $skip));
                }
            }

            $size = $this->partSize($run, $part);
            $data = (string) stream_get_contents($stream, $size);
            if (strlen($data) !== $size) {
                throw new RuntimeException("The local archive {$run->path} is shorter than expected.");
            }

            return $data;
        } finally {
            fclose($stream);
        }
    }

    private function complete(BackupRun $run, bool $uploaded): void
    {
        $run->enter(RunStatus::Completed);
        $run->update([
            'finished_at' => now(), 'uploaded_at' => $uploaded ? now() : null,
            'error' => null, 'next_attempt_at' => null,
        ]);

        if ($uploaded) {
            Log::info('Backup uploaded via WebDAV', ['backup' => $run->path, 'parts' => $run->parts_total]);
        }

        try {
            if ($uploaded && $this->settings->deleteLocalAfterUpload()) {
                $this->archives->delete($run);
            }
            $this->archives->prune();
        } catch (Throwable $e) {
            report($e); // the backup itself is fine
        }

        if ($uploaded) {
            $this->rotate();
        }
    }

    /** Tried again after the next upload. */
    private function rotate(): void
    {
        try {
            if ($this->rotation->isActive()) {
                $this->rotation->run();
            }
        } catch (Throwable $e) {
            Log::error('Backup: WebDAV rotation failed', ['error' => $e->getMessage()]);
            $this->notifier->send('rotation_failed', ['error' => $e->getMessage()]);
        }
    }

    private function attemptFailed(BackupRun $run, string $error, bool $pause = true): void
    {
        Log::error('Backup: WebDAV upload failed', ['backup' => $run->path, 'error' => $error]);

        $attempts = $run->upload_attempts + 1;
        $delays = array_values((array) config('backup-webdav.upload_retry_minutes'));
        $run->update(['upload_attempts' => $attempts]);

        // Without the scheduled command nobody would try again
        $canRetry = $attempts <= count($delays) && config('backup-webdav.process.enabled') && $this->archives->exists($run);

        if ($canRetry) {
            $run->update([
                'status' => RunStatus::UploadPending,
                'error' => mb_substr($error, 0, 5000),
                'next_attempt_at' => $pause ? now()->addMinutes((int) $delays[$attempts - 1]) : null,
            ]);

            return;
        }

        $run->finishWith(RunStatus::Failed, $error);
        $this->notifier->send('upload_failed', ['path' => (string) $run->path, 'error' => $error]);
    }
}

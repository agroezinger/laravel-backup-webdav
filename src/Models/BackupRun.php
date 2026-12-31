<?php

namespace Agroezinger\BackupWebdav\Models;

use Agroezinger\BackupWebdav\Enums\BackupType;
use Agroezinger\BackupWebdav\Enums\RunStatus;
use Agroezinger\BackupWebdav\Enums\RunTrigger;
use Agroezinger\BackupWebdav\Rotation\Protection;
use Agroezinger\BackupWebdav\Rotation\RemoteArchive;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * One backup from request to verified upload – the source for status, history and for resuming an upload.
 *
 * @property RunTrigger $trigger
 * @property BackupType $type
 * @property RunStatus $status
 * @property string|null $comment why it was made, e.g. "before the update to 2.0"; also README-BACKUP.txt in the zip
 * @property string|null $protection not to be deleted: "forever", the last day, or "none" = just removed, see Protection
 * @property RunStatus|null $failed_phase
 * @property array<string, string>|null $phases phase => time it started
 * @property int|null $size_bytes
 * @property int|null $chunk_bytes
 * @property int|null $parts_total
 * @property int $parts_done parts are uploaded in order, so this is also the index of the next part
 * @property int $upload_attempts failed attempts since the last uploaded part
 * @property CarbonInterface|null $next_attempt_at
 * @property CarbonInterface|null $started_at
 * @property CarbonInterface|null $finished_at
 * @property CarbonInterface|null $uploaded_at
 * @property CarbonInterface|null $local_deleted_at
 * @property string|null $remote_folder directory of the rotation (daily/2026-12-15, …), null = directly in the upload directory
 * @property CarbonInterface|null $remote_deleted_at removed from the WebDAV server by the rotation
 */
class BackupRun extends Model
{
    protected $table = 'backup_webdav_runs';

    protected $guarded = [];

    protected $attributes = ['parts_done' => 0, 'upload_attempts' => 0];

    protected function casts(): array
    {
        return [
            'trigger' => RunTrigger::class,
            'type' => BackupType::class,
            'status' => RunStatus::class,
            'failed_phase' => RunStatus::class,
            'phases' => 'array',
            'size_bytes' => 'integer',
            'chunk_bytes' => 'integer',
            'parts_total' => 'integer',
            'parts_done' => 'integer',
            'upload_attempts' => 'integer',
            'next_attempt_at' => 'datetime',
            'started_at' => 'datetime',
            'finished_at' => 'datetime',
            'uploaded_at' => 'datetime',
            'local_deleted_at' => 'datetime',
            'remote_deleted_at' => 'datetime',
        ];
    }

    /** For an archive on the server whose run is no longer in the history. */
    public static function fromArchive(RemoteArchive $archive): self
    {
        $date = $archive->date->setTimezone((string) config('app.timezone', 'UTC'));

        $run = new self([
            'trigger' => RunTrigger::Console, 'type' => $archive->type, 'status' => RunStatus::Completed,
            'remote_name' => $archive->name, 'remote_folder' => $archive->directories()[0] ?: null,
            'path' => $archive->name, 'size_bytes' => $archive->bytes(),
            'parts_total' => count($archive->parts), 'parts_done' => count($archive->parts),
            'started_at' => $date, 'finished_at' => $date, 'uploaded_at' => $date, 'local_deleted_at' => $date,
        ]);
        $run->created_at = $date;
        $run->save();

        return $run;
    }

    /** Null = back into the normal rotation. The archive is moved by the next rotation, but safe from now on. */
    public function protect(?Protection $protection): void
    {
        $this->update(['protection' => $protection?->value() ?? Protection::REMOVED]);
    }

    /** Also when expired. */
    public function protection(): ?Protection
    {
        return Protection::parse($this->protection);
    }

    public function isProtected(): bool
    {
        return $this->protection()?->isExpired() === false;
    }

    public function scopeCreating(Builder $query): void
    {
        $query->whereIn('status', RunStatus::creating());
    }

    public function scopeUploadDue(Builder $query): void
    {
        // `uploading` while nobody holds the process lock = the uploading process died
        $query->where(fn (Builder $q) => $q
            ->where('status', RunStatus::Uploading)
            ->orWhere(fn (Builder $q) => $q
                ->where('status', RunStatus::UploadPending)
                ->where(fn (Builder $q) => $q->whereNull('next_attempt_at')->orWhere('next_attempt_at', '<=', now()))));
    }

    public function enter(RunStatus $status): void
    {
        $this->update([
            'status' => $status,
            'phases' => [...($this->phases ?? []), $status->value => now()->toIso8601String()],
        ]);
    }

    /** Failed or aborted; remembers the phase it happened in. */
    public function finishWith(RunStatus $status, string $error): void
    {
        $this->update([
            'failed_phase' => $this->status->isFinished() ? $this->failed_phase : $this->status,
            'status' => $status,
            'error' => mb_substr($error, 0, 5000),
            'finished_at' => now(),
            'next_attempt_at' => null,
        ]);
    }

    public function hasRemoteArchive(): bool
    {
        return $this->uploaded_at !== null && $this->remote_deleted_at === null;
    }

    public function hasLocalArchive(): bool
    {
        return $this->path !== null && $this->local_deleted_at === null;
    }
}

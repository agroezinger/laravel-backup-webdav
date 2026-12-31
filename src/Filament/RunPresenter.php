<?php

namespace Agroezinger\BackupWebdav\Filament;

use Agroezinger\BackupWebdav\Enums\BackupType;
use Agroezinger\BackupWebdav\Enums\RunStatus;
use Agroezinger\BackupWebdav\Models\BackupRun;
use Agroezinger\BackupWebdav\Rotation\Protection;
use Agroezinger\BackupWebdav\Runs\BackupProgress;
use Carbon\CarbonInterface;
use Filament\Support\Facades\FilamentTimezone;
use Illuminate\Support\Carbon;
use Illuminate\Support\Number;

/** Texts and steps of a run for the backup page. */
final class RunPresenter
{
    /** Minutes a requested backup may wait before the page suspects that the cron is down. */
    private const CRON_PATIENCE = 3;

    /** @return list<array{label: string, state: 'done'|'active'|'paused'|'waiting'|'failed', duration: string|null, detail: string|null}> */
    public static function steps(BackupRun $run, bool $uploads): array
    {
        // step => the statuses it covers; the upload starts when the archive is stored, including any pauses
        $steps = array_filter([
            'database' => $run->type === BackupType::Files ? null : [RunStatus::Preparing, RunStatus::Dumping],
            'archive' => $run->type === BackupType::Files
                ? [RunStatus::Preparing, RunStatus::Zipping, RunStatus::Storing]
                : [RunStatus::Zipping, RunStatus::Storing],
            'upload' => $uploads || $run->parts_total !== null || $run->failed_phase === RunStatus::UploadPending ? [RunStatus::UploadPending, RunStatus::Uploading] : null,
        ]);

        $starts = array_map(fn (array $statuses) => self::firstStart($run, $statuses), $steps);
        $current = $run->status->isFinished() ? $run->failed_phase : $run->status;
        $result = [];
        $reached = false; // the current step: everything before is done, everything after is waiting

        foreach ($steps as $name => $statuses) {
            $isCurrent = $current !== null && in_array($current, $statuses, true);
            $state = match (true) {
                $run->status === RunStatus::Completed => 'done',
                $run->status === RunStatus::Requested, $reached => 'waiting',
                $isCurrent && $run->status->isFinished() => 'failed',
                $isCurrent => self::isPaused($run) ? 'paused' : 'active',
                default => 'done',
            };
            $reached = $reached || $isCurrent;

            $end = null;
            if ($state !== 'waiting') {
                $later = array_filter(array_slice($starts, array_search($name, array_keys($steps), true) + 1));
                $end = reset($later) ?: ($run->finished_at ?? now());
            }

            $result[] = [
                'label' => __("backup-webdav::filament.steps.{$name}"),
                'state' => $state,
                'duration' => $end && $starts[$name] ? self::seconds($starts[$name], $end) : null,
                'detail' => self::detail($run, $name, $state),
            ];
        }

        return $result;
    }

    /** What is going on right now, or why nothing is going on. */
    public static function headline(BackupRun $run, bool $busy): string
    {
        $key = match (true) {
            $run->status === RunStatus::Requested => match (true) {
                self::waitsForCron($run, $busy) => 'cron_missing',
                $busy => 'queued',
                default => 'starting',
            },
            self::isPaused($run) => 'upload_paused',
            ! $busy && $run->status->isCreating() => 'process_gone',
            ! $busy => 'upload_continues',
            default => 'running',
        };

        return __("backup-webdav::filament.headline.{$key}", [
            'time' => self::time($run->status === RunStatus::UploadPending ? $run->next_attempt_at : ($run->started_at ?? $run->created_at)),
            'attempt' => $run->upload_attempts + 1,
        ]);
    }

    /** A failed upload waits for its next attempt. */
    private static function isPaused(BackupRun $run): bool
    {
        return $run->status === RunStatus::UploadPending && $run->next_attempt_at?->isFuture() === true;
    }

    /** Requested minutes ago and nobody took it: `schedule:run` is probably not called. */
    public static function waitsForCron(BackupRun $run, bool $busy): bool
    {
        return $run->status === RunStatus::Requested && ! $busy
            && $run->created_at->lt(now()->subMinutes(self::CRON_PATIENCE));
    }

    public static function progressText(BackupProgress $progress): ?string
    {
        if ($progress->bytes === null) {
            return null;
        }

        $size = self::size($progress->bytes);

        return $progress->percent === null ? $size : __(
            'backup-webdav::filament.progress.'.($progress->estimated ? 'estimated' : 'exact'),
            ['percent' => $progress->percent, 'size' => $size],
        );
    }

    public static function result(BackupRun $run): string
    {
        return __("backup-webdav::filament.status.{$run->status->value}");
    }

    public static function resultColor(BackupRun $run): string
    {
        return match ($run->status) {
            RunStatus::Completed => 'success',
            RunStatus::Failed, RunStatus::Aborted => 'danger',
            RunStatus::Requested => 'gray',
            RunStatus::UploadPending => 'warning',
            default => 'info',
        };
    }

    /** Where the archive is. */
    public static function location(BackupRun $run): ?string
    {
        if ($run->path === null) {
            return null;
        }

        $key = match (true) {
            $run->hasRemoteArchive() => $run->hasLocalArchive() ? 'both' : 'remote',
            $run->hasLocalArchive() => 'local',
            default => 'deleted',
        };

        return __("backup-webdav::filament.location.{$key}");
    }

    /** "Protected until 01/30/2027" */
    public static function protection(?Protection $protection): ?string
    {
        return match (true) {
            $protection === null => null,
            $protection->until === null => __('backup-webdav::filament.protection.is_forever'),
            default => __('backup-webdav::filament.protection.'.($protection->isExpired() ? 'is_expired' : 'is_until'), [
                'date' => Carbon::parse($protection->until)->locale(app()->getLocale())->isoFormat('L'),
            ]),
        };
    }

    public static function duration(BackupRun $run): ?string
    {
        return $run->started_at === null ? null : self::seconds($run->started_at, $run->finished_at ?? now());
    }

    public static function size(int $bytes): string
    {
        return Number::withLocale(app()->getLocale(), fn () => Number::fileSize($bytes, maxPrecision: 1));
    }

    /** "Today at 01:06", in the timezone of the schedule. */
    public static function time(?CarbonInterface $time): string
    {
        return $time === null ? __('backup-webdav::messages.never') : Carbon::instance($time)
            ->timezone(config('backup-webdav.schedule.timezone') ?: FilamentTimezone::get())
            ->locale(app()->getLocale())
            ->calendar(null, ['lastWeek' => 'L LT', 'nextWeek' => 'L LT', 'sameElse' => 'L LT']);
    }

    /** @param  list<RunStatus>  $statuses */
    private static function firstStart(BackupRun $run, array $statuses): ?Carbon
    {
        $starts = array_filter(array_map(fn (RunStatus $status) => $run->phases[$status->value] ?? null, $statuses));

        return $starts === [] ? null : collect($starts)->map(fn (string $start) => Carbon::parse($start))->min();
    }

    private static function detail(BackupRun $run, string $step, string $state): ?string
    {
        return match (true) {
            $step === 'archive' && $run->size_bytes !== null => self::size($run->size_bytes),
            $step === 'upload' && $state === 'done' && $run->parts_total !== null => trans_choice('backup-webdav::filament.parts_done', $run->parts_total),
            $step === 'upload' && $state !== 'waiting' && $run->parts_total !== null => __('backup-webdav::filament.parts', [
                'part' => in_array($state, ['active', 'paused'], true) ? min($run->parts_done + 1, $run->parts_total) : $run->parts_done,
                'total' => $run->parts_total,
            ]),
            default => null,
        };
    }

    private static function seconds(CarbonInterface $from, CarbonInterface $to): string
    {
        $seconds = max(0, $to->getTimestamp() - $from->getTimestamp());

        return $seconds >= 3600
            ? sprintf('%d:%02d:%02d h', intdiv($seconds, 3600), intdiv($seconds, 60) % 60, $seconds % 60)
            : sprintf('%d:%02d min', intdiv($seconds, 60), $seconds % 60);
    }
}

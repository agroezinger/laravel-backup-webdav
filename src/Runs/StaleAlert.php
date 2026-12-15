<?php

namespace Agroezinger\BackupWebdav\Runs;

use Agroezinger\BackupWebdav\Enums\BackupType;
use Agroezinger\BackupWebdav\Enums\RunStatus;
use Agroezinger\BackupWebdav\Models\BackupRun;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\Cache;

/** Is the last complete backup too old? Needs a working cron itself: it cannot report that the cron is down. */
final class StaleAlert
{
    public function __construct(
        private readonly Settings $settings,
        private readonly RunUploader $uploader,
        private readonly Notifier $notifier,
    ) {}

    /** Content date of the last complete backup: a full one, or a database and a files backup. */
    public function lastComplete(): ?CarbonInterface
    {
        $full = $this->last(BackupType::Full);
        $database = $this->last(BackupType::Database);
        $files = $this->last(BackupType::Files);
        $split = $database && $files ? $database->min($files) : null;

        return $full && $split ? $full->max($split) : ($full ?? $split);
    }

    public function isStale(): bool
    {
        // Before the first complete backup, count from the first attempt
        $since = $this->lastComplete() ?? BackupRun::query()->oldest('id')->first()?->created_at;

        return $since !== null && $since->lt(now()->subHours($this->settings->staleAlertHours()));
    }

    public function check(): void
    {
        if (! $this->settings->staleAlertEnabled() || ! $this->isStale()) {
            return;
        }

        // 23 h: the hourly check must not skip to the day after next
        if (Cache::add('backup-webdav:stale-alert', true, now()->addHours(23))) {
            $this->notifier->send('stale', [
                'hours' => $this->settings->staleAlertHours(),
                'last' => $this->lastComplete()?->timezone(config('backup-webdav.schedule.timezone') ?: config('app.timezone'))->format('Y-m-d H:i')
                    ?? __('backup-webdav::messages.never'),
            ]);
        }
    }

    private function last(BackupType $type): ?CarbonInterface
    {
        return BackupRun::query()->where('type', $type)->where('status', RunStatus::Completed)
            ->when($this->uploader->isActive(), fn ($q) => $q->whereNotNull('uploaded_at'))
            ->latest('started_at')->first()?->started_at;
    }
}

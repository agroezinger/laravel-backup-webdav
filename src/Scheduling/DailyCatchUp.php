<?php

namespace Agroezinger\BackupWebdav\Scheduling;

use Carbon\CarbonImmutable;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Support\Facades\Cache;

/**
 * A daily task that is due from a time of day until the end of that day and is started at most once a day.
 *
 * A plain dailyAt('04:30') only runs if `schedule:run` is called in exactly that minute. With a web cron on shared
 * hosting (public/cron.php) a single missed or late call would skip the whole day – this catches it up on the next call.
 * The "started today" marker lives in the default cache store, so use a persistent one (database, redis, file).
 */
final class DailyCatchUp
{
    public function __construct(
        public readonly string $key,
        public readonly string $at,
        public readonly ?string $timezone = null,
    ) {}

    public static function make(string $key, string $at, ?string $timezone = null): self
    {
        return new self($key, $at, $timezone);
    }

    /** Wire the task into a scheduled event: checked every minute, runs once a day from `$at` on. */
    public function apply(Event $event): Event
    {
        return $event->everyMinute()
            ->when(fn () => $this->isDue())
            ->before(fn () => $this->markStarted());
    }

    public function isDue(): bool
    {
        $now = $this->now();

        return $now->format('H:i') >= $this->at && ! $this->startedOn($now);
    }

    public function markStarted(): void
    {
        Cache::forever($this->cacheKey(), $this->now()->toDateString());
    }

    /** Next planned start in the task's timezone; in the past when the task is due today but has not started yet. */
    public function nextRun(): CarbonImmutable
    {
        $now = $this->now();
        $today = $now->setTimeFromTimeString($this->at);

        return $this->startedOn($now) ? $today->addDay() : $today;
    }

    public function timezone(): string
    {
        return $this->timezone ?? (string) config('app.timezone', 'UTC');
    }

    private function startedOn(CarbonImmutable $day): bool
    {
        return Cache::get($this->cacheKey()) === $day->toDateString();
    }

    private function cacheKey(): string
    {
        return 'backup-webdav:daily-catch-up:'.$this->key;
    }

    private function now(): CarbonImmutable
    {
        return CarbonImmutable::now($this->timezone());
    }
}

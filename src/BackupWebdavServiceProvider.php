<?php

namespace Agroezinger\BackupWebdav;

use Agroezinger\BackupWebdav\Commands\CheckCommand;
use Agroezinger\BackupWebdav\Commands\InstallCronCommand;
use Agroezinger\BackupWebdav\Commands\ProcessCommand;
use Agroezinger\BackupWebdav\Commands\RequestCommand;
use Agroezinger\BackupWebdav\Commands\RotateCommand;
use Agroezinger\BackupWebdav\Enums\RunStatus;
use Agroezinger\BackupWebdav\Runs\ProcessLock;
use Agroezinger\BackupWebdav\Runs\RunProcessor;
use Agroezinger\BackupWebdav\Runs\RunRecorder;
use Agroezinger\BackupWebdav\Runs\Settings;
use Agroezinger\BackupWebdav\Scheduling\DailyCatchUp;
use Illuminate\Console\Events\CommandFinished;
use Illuminate\Console\Events\CommandStarting;
use Illuminate\Console\Scheduling\Event as ScheduledEvent;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\ServiceProvider;
use Spatie\Backup\Events\BackupHasFailed;
use Spatie\Backup\Events\BackupManifestWasCreated;
use Spatie\Backup\Events\BackupWasSuccessful;
use Spatie\Backup\Events\BackupZipWasCreated;
use Spatie\Backup\Events\DumpingDatabase;
use Spatie\Backup\Tasks\Backup\DbDumperFactory;
use Spatie\DbDumper\Databases\MySql;

class BackupWebdavServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../config/backup-webdav.php', 'backup-webdav');

        // One instance per process: they hold the lock and the run being recorded
        $this->app->singleton(ProcessLock::class);
        $this->app->singleton(RunRecorder::class);
    }

    public function boot(): void
    {
        $this->loadTranslationsFrom(__DIR__.'/../resources/lang', 'backup-webdav');

        $this->loadViewsFrom(__DIR__.'/../resources/views', 'backup-webdav');

        $this->loadMigrationsFrom(__DIR__.'/../database/migrations');

        $recorder = fn (): RunRecorder => $this->app->make(RunRecorder::class);
        Event::listen(CommandStarting::class, fn (CommandStarting $event) => $recorder()->commandStarting($event));
        Event::listen(CommandFinished::class, fn (CommandFinished $event) => $recorder()->commandFinished($event));
        Event::listen(DumpingDatabase::class, fn () => $recorder()->phase(RunStatus::Dumping));
        Event::listen(BackupManifestWasCreated::class, function (BackupManifestWasCreated $event) use ($recorder) {
            $recorder()->phase(RunStatus::Zipping);
            $recorder()->addReadme($event->manifest);
        });
        Event::listen(BackupZipWasCreated::class, fn () => $recorder()->phase(RunStatus::Storing));
        Event::listen(BackupWasSuccessful::class, fn (BackupWasSuccessful $event) => $recorder()->stored($event));
        Event::listen(BackupHasFailed::class, fn (BackupHasFailed $event) => $recorder()->failed($event));

        if (config('backup-webdav.mariadb_use_mysqldump')) {
            DbDumperFactory::extend('mariadb', fn () => new MySql);
        }

        // Schedule::command('x')->dailyWithCatchUp('04:30') – see DailyCatchUp.
        ScheduledEvent::macro('dailyWithCatchUp', function (string $at, ?string $key = null, ?string $timezone = null) {
            /** @var ScheduledEvent $this */
            return DailyCatchUp::make($key ?? sha1((string) ($this->command ?? $this->description)), $at, $timezone)->apply($this);
        });

        $this->callAfterResolving(Schedule::class, fn (Schedule $schedule) => $this->scheduleBackup($schedule));

        if ($this->app->runningInConsole()) {
            $this->publishes([__DIR__.'/../config/backup-webdav.php' => config_path('backup-webdav.php')], 'backup-webdav-config');
            $this->publishes([__DIR__.'/../resources/lang' => $this->app->langPath('vendor/backup-webdav')], 'backup-webdav-translations');
            $this->commands([InstallCronCommand::class, ProcessCommand::class, RequestCommand::class, CheckCommand::class, RotateCommand::class]);
        }
    }

    private function scheduleBackup(Schedule $schedule): void
    {
        if ($this->app->make(Settings::class)->scheduleEnabled()) {
            $event = $schedule->command('backup-webdav:request');
            $task = BackupWebdav::backupTask();

            config('backup-webdav.schedule.mode') === 'url-cron'
                ? $task->apply($event)
                : $event->dailyAt($task->at)->timezone($task->timezone());
        }

        $schedule->command('backup-webdav:check')->hourly();

        if (config('backup-webdav.process.enabled')) {
            // No withoutOverlapping(): the process lock does that and, unlike a cache lock, survives no dead process
            $event = $schedule->command('backup-webdav:process')->everyMinute()
                ->when(fn () => $this->app->make(RunProcessor::class)->hasWork());

            if (config('backup-webdav.process.background')) {
                $event->runInBackground();
            }
        }
    }
}

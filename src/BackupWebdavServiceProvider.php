<?php

namespace Agroezinger\BackupWebdav;

use Agroezinger\BackupWebdav\Commands\InstallCronCommand;
use Agroezinger\BackupWebdav\Listeners\UploadBackupToWebdav;
use Agroezinger\BackupWebdav\Scheduling\DailyCatchUp;
use Illuminate\Console\Scheduling\Event as ScheduledEvent;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\ServiceProvider;
use Spatie\Backup\Events\BackupWasSuccessful;
use Spatie\Backup\Tasks\Backup\DbDumperFactory;
use Spatie\DbDumper\Databases\MySql;

class BackupWebdavServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../config/backup-webdav.php', 'backup-webdav');
    }

    public function boot(): void
    {
        $this->loadTranslationsFrom(__DIR__.'/../resources/lang', 'backup-webdav');

        Event::listen(BackupWasSuccessful::class, UploadBackupToWebdav::class);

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
            $this->commands([InstallCronCommand::class]);
        }
    }

    private function scheduleBackup(Schedule $schedule): void
    {
        if (! config('backup-webdav.schedule.enabled')) {
            return;
        }

        $event = $schedule->command('backup:run')->withoutOverlapping();
        $task = BackupWebdav::backupTask();

        if (config('backup-webdav.schedule.mode') === 'url-cron') {
            $task->apply($event);

            return;
        }

        $event->dailyAt($task->at)->timezone($task->timezone());
    }
}

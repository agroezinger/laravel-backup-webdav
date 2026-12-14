<?php

use Agroezinger\BackupWebdav\BackupWebdav;
use Agroezinger\BackupWebdav\Runs\ProcessLock;
use Agroezinger\BackupWebdav\Scheduling\DailyCatchUp;
use Carbon\CarbonImmutable;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Auth\User;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Schema;

function dueCommands(): array
{
    return collect(app(Schedule::class)->dueEvents(app()))
        ->filter(fn (Event $event) => $event->filtersPass(app()))
        ->map(fn (Event $event) => str($event->command)->afterLast("'artisan' ")->toString())
        ->values()->all();
}

it('is due from the time of day on and starts once a day', function () {
    $task = DailyCatchUp::make('import', '04:30', 'Europe/Berlin');

    $this->travelTo(CarbonImmutable::parse('2026-12-07 04:29', 'Europe/Berlin'));
    expect($task->isDue())->toBeFalse()
        ->and($task->nextRun()->format('Y-m-d H:i'))->toBe('2026-12-07 04:30');

    // the call at 04:30 was missed – caught up at 07:13
    $this->travelTo(CarbonImmutable::parse('2026-12-07 07:13', 'Europe/Berlin'));
    expect($task->isDue())->toBeTrue()->and($task->nextRun()->isPast())->toBeTrue();

    $task->markStarted();
    expect($task->isDue())->toBeFalse()
        ->and($task->nextRun()->format('Y-m-d H:i'))->toBe('2026-12-08 04:30');
});

it('uses its own timezone, independent of the app timezone', function () {
    config(['app.timezone' => 'UTC']);
    // 04:00 UTC = 05:00 in Berlin (winter time)
    $this->travelTo(CarbonImmutable::parse('2026-12-07 04:00', 'UTC'));

    expect(DailyCatchUp::make('import', '04:30', 'Europe/Berlin')->isDue())->toBeTrue()
        ->and(DailyCatchUp::make('import', '04:30')->isDue())->toBeFalse();
});

it('schedules the backup with a plain dailyAt in scheduler mode', function () {
    config(['backup-webdav.schedule' => ['enabled' => true, 'mode' => 'scheduler', 'at' => '02:00', 'timezone' => 'Europe/Berlin']]);

    $this->travelTo(CarbonImmutable::parse('2026-12-07 02:00', 'Europe/Berlin'));
    expect(dueCommands())->toContain('backup-webdav:request');

    $this->travelTo(CarbonImmutable::parse('2026-12-07 02:01', 'Europe/Berlin'));
    expect(dueCommands())->not->toContain('backup-webdav:request');
});

it('catches up a missed backup in url-cron mode', function () {
    config(['backup-webdav.schedule' => ['enabled' => true, 'mode' => 'url-cron', 'at' => '02:00', 'timezone' => 'Europe/Berlin']]);

    $this->travelTo(CarbonImmutable::parse('2026-12-07 09:05', 'Europe/Berlin'));
    expect(dueCommands())->toContain('backup-webdav:request');

    BackupWebdav::backupTask()->markStarted();
    expect(dueCommands())->not->toContain('backup-webdav:request');
});

it('does not schedule anything when disabled', function () {
    config(['backup-webdav.schedule.enabled' => false]);

    expect(collect(app(Schedule::class)->events())->map->command->filter()->implode(' '))->not->toContain('backup-webdav:request');
});

it('offers dailyWithCatchUp for the app\'s own commands', function () {
    app(Schedule::class)->command('inspire')->dailyWithCatchUp('04:30', 'inspire', 'Europe/Berlin');

    $this->travelTo(CarbonImmutable::parse('2026-12-07 12:00', 'Europe/Berlin'));
    expect(dueCommands())->toContain('inspire');

    DailyCatchUp::make('inspire', '04:30', 'Europe/Berlin')->markStarted();
    expect(dueCommands())->not->toContain('inspire');
});

it('defines the backup gates', function () {
    BackupWebdav::authorizeUsing(fn ($user) => $user->admin === true);

    $admin = new User;
    $admin->admin = true;
    $other = new User;
    $other->admin = false;

    expect(Gate::forUser($admin)->allows('download-backup'))->toBeTrue()
        ->and(Gate::forUser($other)->allows('delete-backup'))->toBeFalse();
});

it('creates public/cron.php with the given php binary', function () {
    $target = public_path('cron.php');
    @unlink($target);

    $this->artisan('backup-webdav:install-cron', ['--php' => '/usr/bin/php85'])->assertSuccessful();

    expect(file_get_contents($target))->toContain("\$php = '/usr/bin/php85';")->not->toContain('{{');
    $this->artisan('backup-webdav:install-cron')->assertFailed();

    unlink($target);
});

it('starts the processor only when there is work and nobody else is at it', function () {
    config(['backup-webdav.schedule.enabled' => false]);
    expect(dueCommands())->not->toContain('backup-webdav:process');

    BackupWebdav::request();
    expect(dueCommands())->toContain('backup-webdav:process');

    app(ProcessLock::class)->acquire();
    expect(dueCommands())->not->toContain('backup-webdav:process');
});

it('does not break the scheduler before the tables exist', function () {
    Schema::drop('backup_webdav_runs');

    expect(dueCommands())->not->toContain('backup-webdav:process');
});

<?php

use Agroezinger\BackupWebdav\BackupWebdav;
use Agroezinger\BackupWebdav\Enums\BackupType;
use Agroezinger\BackupWebdav\Enums\RunStatus;
use Agroezinger\BackupWebdav\Enums\RunTrigger;
use Agroezinger\BackupWebdav\Models\BackupRun;
use Agroezinger\BackupWebdav\Rotation\RemoteRotation;
use Agroezinger\BackupWebdav\Rotation\RotationPlan;
use Agroezinger\BackupWebdav\Runs\ProcessLock;
use Agroezinger\BackupWebdav\Runs\RunProcessor;
use Carbon\CarbonImmutable;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Mail;
use Spatie\Backup\Events\DumpingDatabase;

/** @param  array<string, int>  $keep */
function rotation(array $keep, bool $enabled = true): void
{
    config(['backup-webdav.rotation' => ['enabled' => $enabled, 'daily' => 0, 'weekly' => 0, 'monthly' => 0, 'quarterly' => 0, 'yearly' => 0, ...$keep]]);
}

/** Put an archive on the server: two parts, the second one smaller. */
function remote(string $date, string $type = '', string $folder = '', array $parts = ['01' => 'full', '02' => 'end']): void
{
    $dir = rtrim(test()->workDir.'/dav/backups/app/'.$folder, '/');
    (new Filesystem)->ensureDirectoryExists($dir);
    foreach ($parts as $part => $content) {
        file_put_contents("{$dir}/my-app-{$type}{$date}-01-00-00.zip.part{$part}", $content);
    }
}

/** @return list<string> "tier/date" of every file, one entry per archive; fails if a date directory has the wrong name */
function remoteTree(): array
{
    $root = test()->workDir.'/dav/backups/app/';

    return collect((new Filesystem)->allFiles($root))
        ->map(fn ($file) => preg_replace(['~my-app-~', '~-01-00-00\.zip\.part\d+$~'], '', str_replace($root, '', $file->getPathname())))
        ->map(fn ($path) => preg_replace('~^(\w+)/(\d{4}-\d\d-\d\d)/((?:\w+-)?)\2$~', '$1/$3$2', $path))
        ->unique()->sort()->values()->all();
}

it('keeps the configured number of backups per tier over the years', function () {
    $keep = ['daily' => 7, 'weekly' => 4, 'monthly' => 6, 'quarterly' => 4, 'yearly' => 2];
    $all = $stored = [];

    for ($day = CarbonImmutable::parse('2020-01-01 01:00'); $day->year < 2026; $day = $day->addDay()) {
        $all[$day->format('Y-m-d')] = $stored[$day->format('Y-m-d')] = $day;
        $plan = RotationPlan::make($stored, $keep);
        $stored = array_intersect_key($stored, array_filter($plan));
    }
    $plan = array_filter(RotationPlan::make($stored, $keep));

    // Deleting day by day leaves no gaps: the same periods are covered as when choosing from all that ever existed.
    // Only the day differs, a month is represented by its last weekly backup, a quarter by its last monthly one.
    $periods = fn (array $plan) => array_map(fn ($tier, $day) => $tier->value.' '.$tier->period(CarbonImmutable::parse($day)), $plan, array_keys($plan));
    expect($periods($plan))->toBe($periods(array_filter(RotationPlan::make($all, $keep))))
        ->and(array_count_values(array_map(fn ($tier) => $tier->value, $plan)))->toEqual($keep)
        ->and(array_keys($plan))->toBe([
            '2025-12-31', '2025-12-30', '2025-12-29', '2025-12-28', '2025-12-27', '2025-12-26', '2025-12-25',
            '2025-12-24', '2025-12-21', '2025-12-14', '2025-12-07',
            '2025-11-30', '2025-10-26', '2025-09-28', '2025-08-31', '2025-07-27', '2025-06-29',
            '2025-05-25', '2025-03-30', '2024-12-29', '2024-09-29',
            '2024-06-30', '2023-12-31',
        ]);
});

it('always keeps the newest backup and counts only days with a backup', function () {
    $dates = fn (string ...$days) => array_combine($days, array_map(fn ($day) => CarbonImmutable::parse($day), $days));

    foreach (['daily', 'weekly', 'monthly', 'quarterly', 'yearly'] as $tier) {
        expect(RotationPlan::make($dates('2026-05-01', '2026-05-02'), [$tier => 1])['2026-05-02']?->value)->toBe($tier);
    }
    // Last backups long ago, with gaps
    expect(array_filter(RotationPlan::make($dates('2020-01-01', '2020-02-01', '2020-03-01'), ['daily' => 3])))->toHaveCount(3);
});

it('sorts existing archives into directories and deletes expired ones, parts included', function () {
    $this->startWebdav();
    rotation(['daily' => 2, 'weekly' => 1, 'monthly' => 2]);
    foreach (['2026-12-15', '2026-12-14', '2026-12-13', '2026-12-12', '2026-11-30', '2026-11-29', '2026-10-31', '2026-09-30'] as $date) {
        remote($date);
    }
    remote('2026-12-01', 'database-');
    $foreign = $this->workDir.'/dav/backups/app/other-app-2020-01-01-01-00-00.zip.part01';
    file_put_contents($foreign, 'x');
    file_put_contents($this->workDir.'/dav/backups/app/my-app-notes.txt', 'x');

    app(RemoteRotation::class)->run();

    $expected = [
        'daily/2026-12-14', 'daily/2026-12-15', 'daily/database-2026-12-01',
        'monthly/2026-10-31', 'monthly/2026-11-30', 'my-app-notes.txt', 'other-app-2020-01-01', 'weekly/2026-12-13',
    ];
    $tree = fn () => array_map(fn ($name) => str_replace('notes.txt', 'my-app-notes.txt', $name), remoteTree());
    expect($tree())->toBe($expected)
        ->and(glob($this->workDir.'/dav/backups/app/*/*/*.part02'))->toHaveCount(6)
        ->and(is_dir($this->workDir.'/dav/backups/app/yearly'))->toBeFalse();

    app(RemoteRotation::class)->run(); // nothing left to do
    expect($tree())->toBe($expected);

    // Fewer tiers: their archives are sorted again
    rotation(['daily' => 1]);
    app(RemoteRotation::class)->run();
    expect($tree())->toBe(['daily/2026-12-15', 'daily/database-2026-12-01', 'my-app-notes.txt', 'other-app-2020-01-01']);
});

it('leaves unfinished uploads alone and removes the remains of abandoned ones', function () {
    $this->startWebdav();
    rotation(['daily' => 1]);
    $run = fn (string $date, array $attributes) => BackupRun::create([
        'trigger' => RunTrigger::Schedule, 'type' => BackupType::Full, 'status' => RunStatus::Failed,
        'remote_name' => "my-app-{$date}-01-00-00.zip", 'path' => 'x.zip', 'disk' => 'backups', 'parts_total' => 3, ...$attributes,
    ]);

    remote('2026-12-10');
    remote('2026-12-11');                                                   // can still be retried
    $run('2026-12-11', []);
    remote('2026-12-12');                                                   // given up, local archive gone
    $run('2026-12-12', ['local_deleted_at' => now()]);
    remote('2026-12-13', parts: ['01' => 'full', '02' => 'full']);          // not in the history, ends with a full part
    remote('2026-12-14', parts: ['01' => 'full', '03' => 'end']);           // gap
    remote('2026-12-15');                                                   // a part is missing according to the history
    $run('2026-12-15', ['status' => RunStatus::Completed, 'uploaded_at' => now()]);

    app(RemoteRotation::class)->run();

    expect(remoteTree())->toBe(['2026-12-11', '2026-12-13', '2026-12-14', '2026-12-15', 'daily/2026-12-10']);
});

it('finishes an interrupted move or deletion', function () {
    $this->startWebdav();
    rotation(['daily' => 2]);
    remote('2026-12-15', folder: 'daily', parts: ['01' => 'full']);
    remote('2026-12-15', parts: ['02' => 'end']);
    remote('2026-12-14', folder: 'daily', parts: ['01' => 'fu', '02' => 'end']); // copied only in part
    remote('2026-12-14', parts: ['01' => 'full']);
    remote('2026-12-13', folder: 'daily', parts: ['02' => 'end']);

    app(RemoteRotation::class)->run();

    expect(remoteTree())->toBe(['daily/2026-12-14', 'daily/2026-12-15'])
        ->and(file_get_contents($this->workDir.'/dav/backups/app/daily/2026-12-14/my-app-2026-12-14-01-00-00.zip.part01'))->toBe('full')
        ->and(glob($this->workDir.'/dav/backups/app/daily/*/*'))->toHaveCount(4);
});

it('moves archives from the layout of 2.0 and removes only empty directories', function () {
    $this->startWebdav();
    $root = $this->workDir.'/dav/backups/app';
    rotation(['daily' => 1, 'weekly' => 1]);
    remote('2026-12-15', folder: 'daily');                  // 2.0
    remote('2026-12-12', folder: 'daily/2026-12-12');       // moves on
    remote('2026-12-05', folder: 'weekly/2026-12-05');      // expires
    remote('2026-12-04', folder: 'weekly/2026-12-04');      // expires, but there is something else in it
    file_put_contents($root.'/weekly/2026-12-04/notes.txt', 'x');
    mkdir($root.'/weekly/2026-12-03/keep', recursive: true);
    mkdir($root.'/weekly/mine');

    app(RemoteRotation::class)->run();

    $directories = collect(glob($root.'/*/*', GLOB_ONLYDIR))->map(fn ($dir) => str_replace($root.'/', '', $dir))->all();
    expect($directories)->toBe(['daily/2026-12-15', 'weekly/2026-12-03', 'weekly/2026-12-04', 'weekly/2026-12-12', 'weekly/mine'])
        ->and(remoteTree())->toBe(['daily/2026-12-15', 'weekly/2026-12-04/notes.txt', 'weekly/2026-12-12']);
});

it('names the directories after the local date', function () {
    $this->startWebdav();
    rotation(['daily' => 1]);
    config(['app.timezone' => 'UTC', 'backup-webdav.schedule.timezone' => 'Europe/Berlin']);
    mkdir($this->workDir.'/dav/backups/app', recursive: true);
    file_put_contents($this->workDir.'/dav/backups/app/my-app-2026-07-14-23-30-00.zip.part01', 'x'); // 01:30 in Berlin

    app(RemoteRotation::class)->run();

    expect($this->workDir.'/dav/backups/app/daily/2026-07-15/my-app-2026-07-14-23-30-00.zip.part01')->toBeFile();
});

it('rotates after every upload and records where the archive is', function () {
    $this->startWebdav();
    rotation(['daily' => 2]);
    file_put_contents($this->workDir.'/source/data.bin', random_bytes(1_500_000));

    foreach (['2026-12-13', '2026-12-14', '2026-12-15'] as $day) {
        $this->travelTo("{$day} 01:00:00");
        BackupWebdav::request(BackupType::Files);
        app(RunProcessor::class)->process();
    }

    expect(remoteTree())->toBe(['daily/files-2026-12-14', 'daily/files-2026-12-15'])
        ->and(BackupRun::orderBy('id')->get()->map->hasRemoteArchive()->all())->toBe([false, true, true])
        ->and(BackupRun::latest('id')->first()->remote_folder)->toBe('daily/2026-12-15');
});

it('knows the type of a backup that was started directly', function (array $options, BackupType $type, string $prefix) {
    $this->travelTo(now()->setDate(2026, 12, 15)->setTime(12, 0)); // the day of the file names below
    $this->startWebdav();
    rotation(['daily' => 1]);
    file_put_contents($this->workDir.'/source/data.bin', 'x');
    config(['backup.backup.source.databases' => ['sqlite']]);
    Event::listen(DumpingDatabase::class, fn () => throw new RuntimeException('no sqlite3 here')); // the recorder comes first

    Artisan::call('backup:run', $options);

    expect(BackupRun::sole()->type)->toBe($type);
    if (BackupRun::sole()->remote_name !== null) {
        expect(BackupRun::sole()->remote_name)->toStartWith($prefix)
            ->and(BackupRun::sole()->remote_folder)->toBe('daily/2026-12-15'); // recognised by the rotation
    }
})->with([
    'console' => [['--only-files' => true], BackupType::Files, 'my-app-files-2'],
    // as shuvroroy/filament-spatie-laravel-backup does it
    'shuvroroy, files' => [['--only-db' => false, '--only-files' => true, '--filename' => 'only-files-2026-12-15-02-00-00.zip'], BackupType::Files, 'my-app-files-2026-12-15'],
    'shuvroroy, database' => [['--only-db' => true, '--only-files' => false, '--filename' => 'only-db-2026-12-15-02-00-00.zip'], BackupType::Database, 'my-app-database-2026-12-15'],
    'shuvroroy, all' => [['--only-db' => false, '--only-files' => false, '--filename' => null], BackupType::Full, 'my-app-2'],
]);

it('deletes nothing when something goes wrong, mails and does not fail the backup', function (string $method) {
    $this->startWebdav();
    rotation(['daily' => 1]);
    remote('2020-01-01');
    remote('2020-01-02', folder: 'daily/2020-01-02');
    touch($this->workDir.'/dav/fail-'.$method);
    file_put_contents($this->workDir.'/source/data.bin', random_bytes(1000));

    BackupWebdav::request();
    app(RunProcessor::class)->process();

    $mails = Mail::mailer('array')->getSymfonyTransport()->messages();
    expect(BackupRun::sole()->status)->toBe(RunStatus::Completed)
        ->and(remoteTree())->toContain('2020-01-01', 'daily/2020-01-02')
        ->and($mails)->toHaveCount(1)
        ->and($mails[0]->getOriginalMessage()->getSubject())->toContain('rotation');
})->with(['PROPFIND', 'MOVE']);

it('does nothing unless it is switched on', function () {
    $this->startWebdav();
    remote('2020-01-01');
    rotation(['daily' => 1], enabled: false);
    file_put_contents($this->workDir.'/source/data.bin', random_bytes(1000));
    BackupWebdav::request();
    app(RunProcessor::class)->process();

    expect(remoteTree())->toContain('2020-01-01')->and(is_dir($this->workDir.'/dav/backups/app/daily'))->toBeFalse()
        ->and(Artisan::call('backup-webdav:rotate'))->toBe(1);

    rotation([]); // zeros only
    expect(app(RemoteRotation::class)->isActive())->toBeFalse();
});

it('shows with --dry-run what would happen', function () {
    $this->startWebdav();
    remote('2026-12-14');
    remote('2026-12-15');
    rotation(['daily' => 1], enabled: false);

    expect(Artisan::call('backup-webdav:rotate', ['--dry-run' => true]))->toBe(0)
        ->and(Artisan::output())->toContain('my-app-2026-12-15-01-00-00.zip', '/daily', 'move', 'delete', 'nothing was changed')
        ->and(remoteTree())->toBe(['2026-12-14', '2026-12-15']);

    rotation(['daily' => 1]);
    app(ProcessLock::class)->acquire();
    expect(Artisan::call('backup-webdav:rotate'))->toBe(1);
    app(ProcessLock::class)->release();

    expect(Artisan::call('backup-webdav:rotate'))->toBe(0)->and(remoteTree())->toBe(['daily/2026-12-15']);
});

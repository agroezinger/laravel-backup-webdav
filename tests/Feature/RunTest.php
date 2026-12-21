<?php

use Agroezinger\BackupWebdav\BackupWebdav;
use Agroezinger\BackupWebdav\Enums\BackupType;
use Agroezinger\BackupWebdav\Enums\RunStatus;
use Agroezinger\BackupWebdav\Enums\RunTrigger;
use Agroezinger\BackupWebdav\Models\BackupRun;
use Agroezinger\BackupWebdav\Runs\BackupProgress;
use Agroezinger\BackupWebdav\Runs\ProcessLock;
use Agroezinger\BackupWebdav\Runs\RunProcessor;
use Agroezinger\BackupWebdav\Runs\RunUploader;
use Agroezinger\BackupWebdav\Runs\Settings;
use Agroezinger\BackupWebdav\Runs\StaleAlert;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Spatie\Backup\Events\BackupManifestWasCreated;
use Spatie\Backup\Events\BackupZipWasCreated;

/** Incompressible, so the zip is about as big: 3.5 MB = 4 parts of 1 MB. */
function fillSource(int $bytes = 3_600_000): void
{
    file_put_contents(test()->workDir.'/source/data.bin', random_bytes($bytes));
}

function process(): bool
{
    return app(RunProcessor::class)->process();
}

/** @return list<string> */
function mailSubjects(): array
{
    return collect(Mail::mailer('array')->getSymfonyTransport()->messages())
        ->map(fn ($message) => $message->getOriginalMessage()->getSubject())->values()->all();
}

/** @return list<string> */
function localArchives(): array
{
    return Storage::disk('backups')->allFiles();
}

it('creates and uploads a requested backup, verified and restorable', function () {
    $this->startWebdav();
    fillSource();

    $run = BackupWebdav::request(BackupType::Files, by: 'Alex');
    expect($run->status)->toBe(RunStatus::Requested)
        ->and(BackupWebdav::request(BackupType::Files)->is($run))->toBeTrue(); // second click

    expect(process())->toBeTrue();
    $run->refresh();

    expect($run->status)->toBe(RunStatus::Completed)
        ->and($run->error)->toBeNull()
        ->and($run->trigger)->toBe(RunTrigger::Manual)
        ->and($run->triggered_by)->toBe('Alex')
        ->and($run->parts_done)->toBe(4)->and($run->parts_total)->toBe(4)
        ->and($run->uploaded_at)->not->toBeNull()->and($run->local_deleted_at)->not->toBeNull()
        ->and(array_keys($run->phases))->toBe(['preparing', 'zipping', 'storing', 'upload_pending', 'uploading', 'completed'])
        ->and(localArchives())->toBe([])
        ->and(app(ProcessLock::class)->isBusy())->toBeFalse();

    // cat name.zip.part* > name.zip
    $parts = glob($this->workDir.'/dav/backups/app/my-app-files-*.zip.part*');
    expect($parts)->toHaveCount(4);
    file_put_contents($this->workDir.'/joined.zip', implode('', array_map('file_get_contents', $parts)));
    $zip = new ZipArchive;
    $zip->open($this->workDir.'/joined.zip');
    expect($zip->getFromName('data.bin'))->toBe(file_get_contents($this->workDir.'/source/data.bin'));
});

it('puts the comment into the zip as README-BACKUP.txt', function () {
    fillSource(10_000);

    BackupWebdav::request(BackupType::Files, by: 'Alex', comment: 'Before the update to 2.0');
    process();
    $this->travel(2)->seconds(); // file names have seconds
    BackupWebdav::request(BackupType::Files); // without a comment: no readme
    process();

    [$files, $plain] = BackupRun::query()->orderBy('id')->get()->all(); // no WebDAV server: the zips stay local
    expect($files->hasLocalArchive())->toBeTrue()->and($plain->hasLocalArchive())->toBeTrue();

    $zip = new ZipArchive;
    $zip->open(Storage::disk('backups')->path($files->path));
    $readme = $zip->getFromName('README-BACKUP.txt');
    expect($readme)->toContain('Before the update to 2.0')->toContain('Files only')->toContain('Alex')
        ->and($zip->getFromName('data.bin'))->not->toBeFalse();
    $zip->close();

    $zip->open(Storage::disk('backups')->path($plain->path));
    expect($zip->getFromName('README-BACKUP.txt'))->toBeFalse();
});

it('keeps the waiting request and takes the newer comment', function () {
    $run = BackupWebdav::request(BackupType::Full, comment: 'first');
    expect(BackupWebdav::request(BackupType::Full)->is($run))->toBeTrue()
        ->and($run->refresh()->comment)->toBe('first')
        ->and(BackupWebdav::request(BackupType::Full, comment: 'second')->refresh()->comment)->toBe('second');

    Artisan::call('backup-webdav:request', ['--type' => 'database', '--comment' => 'from the console']);
    expect(BackupRun::query()->where('type', BackupType::Database)->sole()->comment)->toBe('from the console');
});

it('continues the upload at the first missing part after an error', function () {
    $this->startWebdav();
    fillSource();
    $fail = $this->workDir.'/dav/fail';
    BackupRun::updated(fn (BackupRun $run) => $run->wasChanged('parts_done') && $run->parts_done === 2 && touch($fail));

    BackupWebdav::request();
    process();
    $run = BackupRun::sole();

    expect($run->status)->toBe(RunStatus::UploadPending)
        ->and($run->parts_done)->toBe(2)
        ->and($run->error)->toContain('503')
        ->and($run->next_attempt_at->isFuture())->toBeTrue()
        ->and(localArchives())->toHaveCount(1)
        ->and(mailSubjects())->toBe([]);

    unlink($fail);
    process(); // not due yet
    expect($this->puts())->toHaveCount(2);

    $this->travel(2)->minutes();
    process();
    $run->refresh();

    expect($run->status)->toBe(RunStatus::Completed)
        ->and(array_map(fn ($name) => substr($name, -2), $this->puts()))->toBe(['01', '02', '03', '04'])
        ->and(BackupRun::count())->toBe(1);
});

it('gives up after the last attempt, mails once and can be retried by hand', function () {
    $this->startWebdav();
    fillSource(1000);
    touch($this->workDir.'/dav/fail');

    BackupWebdav::request();
    for ($i = 0; $i < 8; $i++) {
        process();
        $this->travel(61)->minutes();
    }
    $run = BackupRun::sole();

    expect($run->status)->toBe(RunStatus::Failed)
        ->and($run->failed_phase)->toBe(RunStatus::Uploading)
        ->and($run->upload_attempts)->toBe(5)
        ->and(mailSubjects())->toHaveCount(1)
        ->and(localArchives())->toHaveCount(1);

    unlink($this->workDir.'/dav/fail');
    app(RunUploader::class)->retry($run);
    process();

    expect($run->refresh()->status)->toBe(RunStatus::Completed)->and($run->error)->toBeNull();
});

it('uploads a part again when its size on the server is wrong', function () {
    $this->startWebdav();
    fillSource();
    BackupRun::updated(function (BackupRun $run) {
        if ($run->wasChanged('parts_done') && $run->parts_done === 4) {
            file_put_contents(glob($this->workDir.'/dav/backups/app/*.part02')[0], 'truncated');
        }
    });

    BackupWebdav::request();
    process();

    expect(BackupRun::sole()->status)->toBe(RunStatus::Completed)
        ->and(array_map(fn ($name) => substr($name, -2), $this->puts()))->toBe(['01', '02', '03', '04', '02'])
        ->and(filesize(glob($this->workDir.'/dav/backups/app/*.part02')[0]))->toBe(1024 * 1024);
});

it('reports a backup whose process was killed and does not restart it', function (string $event, RunStatus $phase) {
    $this->startWebdav();
    fillSource();
    BackupWebdav::request();

    $signal = $this->inChildProcess(function () use ($event) {
        Event::listen($event, fn () => posix_kill(getmypid(), SIGKILL));
        process();
    });
    expect($signal)->toBe(SIGKILL)
        ->and(BackupRun::sole()->status)->toBe($phase)
        ->and(is_dir(BackupProgress::temporaryDirectory()))->toBeTrue()
        ->and(app(ProcessLock::class)->isBusy())->toBeFalse() // released by the operating system
        ->and(app(RunProcessor::class)->hasWork())->toBeTrue();

    process();
    $run = BackupRun::sole();

    expect($run->status)->toBe(RunStatus::Aborted)
        ->and($run->failed_phase)->toBe($phase)
        ->and(mailSubjects())->toHaveCount(1)
        ->and(is_dir(BackupProgress::temporaryDirectory()))->toBeFalse()
        ->and(localArchives())->toBe([])
        ->and(app(RunProcessor::class)->hasWork())->toBeFalse();
})->with([
    'zip' => [BackupManifestWasCreated::class, RunStatus::Zipping],
    'storing' => [BackupZipWasCreated::class, RunStatus::Storing],
]);

it('continues the upload when its process was killed', function () {
    $this->startWebdav();
    fillSource();
    BackupWebdav::request();

    $signal = $this->inChildProcess(function () {
        BackupRun::updated(fn (BackupRun $run) => $run->wasChanged('parts_done') && $run->parts_done === 3 && posix_kill(getmypid(), SIGKILL));
        process();
    });
    expect($signal)->toBe(SIGKILL)->and(BackupRun::sole()->status)->toBe(RunStatus::Uploading);

    process();

    expect(BackupRun::sole()->status)->toBe(RunStatus::Completed)
        ->and(array_map(fn ($name) => substr($name, -2), $this->puts()))->toBe(['01', '02', '03', '04'])
        ->and(mailSubjects())->toBe([]);
});

it('spreads the work over several processes when the host limits their run time', function () {
    $this->startWebdav();
    fillSource();
    // So short that every process uploads just one part
    config(['backup-webdav.process.max_minutes' => 0.00001]);
    BackupWebdav::request(BackupType::Files);
    BackupWebdav::request(BackupType::Database);

    process();
    $run = BackupRun::query()->oldest('id')->first();
    expect($run->status)->toBe(RunStatus::UploadPending)->and($run->parts_done)->toBe(0) // archive only
        ->and(BackupRun::query()->latest('id')->first()->status)->toBe(RunStatus::Requested);

    foreach ([1, 2, 3] as $parts) {
        process();
        expect($run->refresh()->status)->toBe(RunStatus::UploadPending)->and($run->parts_done)->toBe($parts)
            ->and($run->upload_attempts)->toBe(0)
            ->and(app(RunProcessor::class)->hasWork())->toBeTrue();
    }

    process();
    expect($run->refresh()->status)->toBe(RunStatus::Completed)
        ->and($this->puts())->toHaveCount(4)->and(mailSubjects())->toBe([]);
});

it('completes a backup in one process without uploads, even with a time limit', function () {
    fillSource(1000);
    config(['backup-webdav.process.max_minutes' => 8, 'backup-webdav.upload_enabled' => false]);
    BackupWebdav::request(BackupType::Files);

    process();

    expect(BackupRun::sole()->status)->toBe(RunStatus::Completed);
});

it('records backup:run started directly and uploads right away', function () {
    $this->startWebdav();
    fillSource(1000);

    expect(Artisan::call('backup:run', ['--only-files' => true]))->toBe(0);
    $run = BackupRun::sole();

    expect($run->trigger)->toBe(RunTrigger::Console)
        ->and($run->type)->toBe(BackupType::Files)
        ->and($run->status)->toBe(RunStatus::Completed)
        ->and($run->uploaded_at)->not->toBeNull()
        ->and(app(ProcessLock::class)->isBusy())->toBeFalse();
});

it('refuses a second backup while one is running', function () {
    fillSource(1000);
    $other = fopen(config('backup-webdav.lock_file'), 'c');
    flock($other, LOCK_EX);

    expect(process())->toBeFalse()
        ->and(fn () => Artisan::call('backup:run'))->toThrow(RuntimeException::class)
        ->and(BackupRun::count())->toBe(0);

    flock($other, LOCK_UN);
    expect(Artisan::call('backup:run', ['--disable-notifications' => true]))->toBe(0);
});

it('records why a backup failed', function () {
    config(['backup.backup.source.files.include' => [$this->workDir.'/missing']]);
    BackupWebdav::request();
    process();
    $run = BackupRun::sole();

    expect($run->status)->toBe(RunStatus::Failed)
        ->and($run->error)->not->toBeEmpty()
        ->and($run->failed_phase?->isCreating())->toBeTrue()
        ->and(app(ProcessLock::class)->isBusy())->toBeFalse();
});

it('still backs up when recording is impossible', function () {
    config(['backup-webdav.webdav.url' => null]);
    Schema::drop('backup_webdav_runs');
    fillSource(1000);

    expect(Artisan::call('backup:run'))->toBe(0)->and(localArchives())->toHaveCount(1);
});

it('keeps only the configured number of local archives when uploads are off', function () {
    $settings = app(Settings::class);
    $settings->set('upload_enabled', false);
    Storage::disk('backups')->put('My App/foreign.zip', 'not ours');
    fillSource(1000);

    $backup = function () {
        $this->travel(1)->minutes();
        BackupWebdav::request();
        process();
    };

    $backup();
    $backup();
    $backup();
    expect(localArchives())->toHaveCount(4); // default: keep all

    $settings->set('keep_local', 2);
    $backup();

    expect(BackupRun::whereNull('local_deleted_at')->pluck('id')->all())->toBe([3, 4])
        ->and(localArchives())->toHaveCount(3)->toContain('My App/foreign.zip')
        ->and(BackupRun::latest('id')->first()->uploaded_at)->toBeNull();
});

it('prefers stored settings over the config', function () {
    config(['backup-webdav.stale_alert.hours' => 26]);
    $settings = app(Settings::class);
    expect($settings->staleAlertHours())->toBe(26);

    $settings->set('stale_alert_hours', 48);
    expect($settings->staleAlertHours())->toBe(48);

    $settings->forget('stale_alert_hours');
    expect($settings->staleAlertHours())->toBe(26)
        ->and(fn () => $settings->set('password', 'x'))->toThrow(InvalidArgumentException::class);
});

it('mails once a day when no complete backup has arrived', function () {
    $alert = app(StaleAlert::class);
    $alert->check();
    expect(mailSubjects())->toBe([]); // nothing recorded yet

    $run = fn (BackupType $type, bool $uploaded = true) => BackupRun::create([
        'trigger' => RunTrigger::Schedule, 'type' => $type, 'status' => RunStatus::Completed,
        'started_at' => now(), 'uploaded_at' => $uploaded ? now() : null,
    ]);
    $run(BackupType::Full);

    $this->travel(25)->hours();
    $alert->check();
    expect(mailSubjects())->toHaveCount(0);

    $run(BackupType::Full, uploaded: false); // never reached the server
    $run(BackupType::Database);              // not complete
    $this->travel(2)->hours();
    $alert->check();
    $alert->check();
    expect(mailSubjects())->toHaveCount(1);

    $run(BackupType::Files); // database + files = complete
    expect($alert->isStale())->toBeFalse();

    $this->travel(30)->hours();
    $alert->check();
    expect(mailSubjects())->toHaveCount(2);

    app(Settings::class)->set('stale_alert_enabled', false);
    $this->travel(30)->hours();
    $alert->check();
    expect(mailSubjects())->toHaveCount(2);
});

it('measures the progress from outside', function () {
    BackupRun::create(['trigger' => RunTrigger::Schedule, 'type' => BackupType::Full, 'status' => RunStatus::Completed, 'size_bytes' => 1000]);
    $run = BackupRun::create(['trigger' => RunTrigger::Manual, 'type' => BackupType::Full, 'status' => RunStatus::Zipping]);
    mkdir(BackupProgress::temporaryDirectory(), recursive: true);
    file_put_contents(BackupProgress::temporaryDirectory().'/2026-12-14-01-00-00.zip.AbC123', str_repeat('x', 400));

    $progress = BackupProgress::of($run);
    expect($progress->bytes)->toBe(400)->and($progress->percent)->toBe(40)->and($progress->estimated)->toBeTrue();

    $run->update(['status' => RunStatus::Uploading, 'size_bytes' => 650, 'chunk_bytes' => 100, 'parts_total' => 7, 'parts_done' => 4]);
    $progress = BackupProgress::of($run);
    expect($progress->bytes)->toBe(400)->and($progress->percent)->toBe(57)->and($progress->estimated)->toBeFalse();
});

it('does not use a stored password in another environment', function () {
    config(['app.env' => 'production']);
    $settings = app(Settings::class);
    $settings->set('webdav_password', 'secret');
    expect($settings->webdav()['password'])->toBe('secret')->and(app(RunUploader::class)->isActive())->toBeTrue();

    config(['app.env' => 'local']); // e.g. the production database on a developer's machine
    expect($settings->passwordIsUnusable())->toBeTrue()->and(app(RunUploader::class)->isActive())->toBeFalse();
});

it('takes schedule, time limit and recipient from the stored settings', function () {
    $settings = app(Settings::class);
    $settings->save(['schedule_enabled' => true, 'schedule_at' => '04:30', 'process_max_minutes' => 5, 'notify_mail' => 'new@example.test']);

    $event = collect(app(Schedule::class)->events())->first(fn ($event) => str_contains((string) $event->command, 'backup-webdav:request'));
    expect($event->expression)->toBe('30 4 * * *')
        ->and(BackupWebdav::nextRun()->format('H:i'))->toBe('04:30')
        ->and($settings->processMaxMinutes())->toBe(5.0)
        ->and($settings->notifyMail())->toBe('new@example.test');
});

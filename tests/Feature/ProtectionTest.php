<?php

use Agroezinger\BackupWebdav\BackupWebdav;
use Agroezinger\BackupWebdav\Enums\BackupType;
use Agroezinger\BackupWebdav\Enums\RunStatus;
use Agroezinger\BackupWebdav\Enums\RunTrigger;
use Agroezinger\BackupWebdav\Models\BackupRun;
use Agroezinger\BackupWebdav\Rotation\Protection;
use Agroezinger\BackupWebdav\Rotation\RemoteRotation;
use Agroezinger\BackupWebdav\Runs\LocalArchives;
use Agroezinger\BackupWebdav\Runs\RunProcessor;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Storage;

function uploadedRun(string $date, ?Protection $protection = null): BackupRun
{
    return BackupRun::create([
        'trigger' => RunTrigger::Schedule, 'type' => BackupType::Full, 'status' => RunStatus::Completed, 'uploaded_at' => now(),
        'remote_name' => "my-app-{$date}-01-00-00.zip", 'parts_total' => 2, 'protection' => $protection?->value(),
    ]);
}

/** @return list<string> directory of every archive */
function protectedTree(): array
{
    return array_values(array_unique(array_map(
        fn ($file) => str_replace(test()->workDir.'/dav/backups/app/', '', dirname($file)),
        glob(test()->workDir.'/dav/backups/app/*/*/*.part*'),
    )));
}

it('keeps the backup made before an update although a newer one of the same day follows', function () {
    $this->startWebdav();
    rotation(['daily' => 2]);
    file_put_contents($this->workDir.'/source/data.bin', 'x');
    $backup = function (string $time, ?Protection $protection = null) {
        $this->travelTo($time);
        BackupWebdav::request(BackupType::Files, protection: $protection);
        app(RunProcessor::class)->process();
    };

    $backup('2026-12-29 02:00:00');
    $backup('2026-12-30 02:00:00');
    $backup('2026-12-31 01:00:00', Protection::forever());
    expect(protectedTree())->toBe(['daily/2026-12-29', 'daily/2026-12-30', 'protected/2026-12-31_forever']);

    $backup('2026-12-31 02:00:00');
    // The regular ones are the same as without the protected backup
    expect(protectedTree())->toBe(['daily/2026-12-30', 'daily/2026-12-31', 'protected/2026-12-31_forever'])
        ->and(BackupRun::query()->where('protection', 'forever')->sole()->remote_folder)->toBe('protected/2026-12-31_forever');

    $backup('2028-01-01 02:00:00');
    expect(protectedTree())->toContain('protected/2026-12-31_forever');
});

it('deletes a backup after its last day, but only when there is a newer regular one', function () {
    $this->startWebdav();
    rotation(['daily' => 5]);
    $this->travelTo('2026-12-31 12:00:00');
    remote('2026-12-31');
    $run = uploadedRun('2026-12-31', Protection::days(30));
    $folder = 'protected/2026-12-31_until-2027-01-30';

    app(RemoteRotation::class)->run();
    expect(protectedTree())->toBe([$folder])->and($run->refresh()->remote_folder)->toBe($folder);

    $this->travelTo('2027-01-31 12:00:00'); // expired, but the only one
    app(RemoteRotation::class)->run();
    expect(protectedTree())->toBe([$folder]);

    $this->travelTo('2027-01-30 23:00:00'); // last day
    remote('2027-01-30');
    app(RemoteRotation::class)->run();
    expect(protectedTree())->toBe(['daily/2027-01-30', $folder]);

    $this->travelTo('2027-01-31 12:00:00');
    app(RemoteRotation::class)->run();
    expect(protectedTree())->toBe(['daily/2027-01-30'])->and($run->refresh()->remote_deleted_at)->not->toBeNull();
});

it('knows from the directory that a backup is protected, without the history', function () {
    $this->startWebdav();
    rotation(['daily' => 1]);
    $this->travelTo('2026-12-31 12:00:00');
    remote('2026-12-31');
    remote('2026-12-01', folder: 'protected/2026-12-01_forever');
    remote('2026-12-02', folder: 'protected/2026-12-02_until-2027-01-05');
    remote('2026-12-03', folder: 'protected/2026-12-03_until-2026-12-30'); // expired
    remote('2026-12-04', folder: 'protected');                             // put there by hand
    remote('2026-12-05');                                                  // move was interrupted
    remote('2026-12-05', folder: 'protected/2026-12-05_forever', parts: ['01' => 'full']);
    unlink($this->workDir.'/dav/backups/app/my-app-2026-12-05-01-00-00.zip.part01');

    app(RemoteRotation::class)->run();

    expect(protectedTree())->toBe([
        'daily/2026-12-31', 'protected/2026-12-01_forever', 'protected/2026-12-02_until-2027-01-05',
        'protected/2026-12-04_forever', 'protected/2026-12-05_forever',
    ])->and(glob($this->workDir.'/dav/backups/app/protected/*/*'))->toHaveCount(8);
});

it('protects a stored backup later, extends it and puts it back into the rotation', function () {
    $this->startWebdav();
    rotation(['daily' => 1]);
    $this->travelTo('2026-12-31 12:00:00');
    remote('2026-12-30');
    $run = uploadedRun('2026-12-30');
    app(RemoteRotation::class)->run();
    expect(protectedTree())->toBe(['daily/2026-12-30']);

    remote('2026-12-31');
    $run->protect(Protection::days(5));
    app(RemoteRotation::class)->run();
    expect(protectedTree())->toBe(['daily/2026-12-31', 'protected/2026-12-30_until-2027-01-05']);

    $run->protect(Protection::forever());
    app(RemoteRotation::class)->run();
    expect(protectedTree())->toBe(['daily/2026-12-31', 'protected/2026-12-30_forever']);

    rotation(['daily' => 2]);
    $run->protect(null);
    app(RemoteRotation::class)->run();
    expect(protectedTree())->toBe(['daily/2026-12-30', 'daily/2026-12-31'])->and($run->refresh()->protection)->toBeNull();
});

it('does not count protected archives for keep_local and keeps their history', function () {
    config(['backup-webdav.keep_local' => 1, 'backup-webdav.history_days' => 30]);
    $local = function (string $name, array $attributes = []) {
        Storage::disk('backups')->put($name, 'x');

        return BackupRun::create(['trigger' => RunTrigger::Manual, 'type' => BackupType::Full, 'status' => RunStatus::Completed, 'disk' => 'backups', 'path' => $name, ...$attributes]);
    };
    $protected = $local('a.zip', ['protection' => 'forever']);
    $old = $local('b.zip');
    $new = $local('c.zip');
    $remote = uploadedRun('2026-01-01', Protection::forever());
    $gone = uploadedRun('2026-01-02', Protection::forever());
    $gone->update(['remote_deleted_at' => now()]);
    BackupRun::query()->whereKey([$remote->id, $gone->id])->update(['created_at' => now()->subDays(90)]);

    app(LocalArchives::class)->prune();

    expect($protected->refresh()->hasLocalArchive())->toBeTrue()
        ->and($old->refresh()->hasLocalArchive())->toBeFalse()
        ->and($new->refresh()->hasLocalArchive())->toBeTrue()
        ->and(BackupRun::find($remote->id))->not->toBeNull()
        ->and(BackupRun::find($gone->id))->toBeNull();
});

it('takes --keep on the console', function (string $keep, int $exitCode, ?string $stored) {
    $this->travelTo('2026-12-31 12:00:00');

    expect(Artisan::call('backup-webdav:request', ['--keep' => $keep]))->toBe($exitCode)
        ->and(BackupRun::query()->value('protection'))->toBe($stored);
})->with([
    ['forever', 0, 'forever'], ['30', 0, '2027-01-30'], ['0', 1, null], ['-3', 1, null], ['soon', 1, null], ['99999', 1, null],
]);

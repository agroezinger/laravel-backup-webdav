<?php

use Agroezinger\BackupWebdav\Enums\RunStatus;
use Agroezinger\BackupWebdav\Models\BackupRun;
use Agroezinger\BackupWebdav\WebdavUploader;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Spatie\Backup\Events\BackupWasSuccessful;

it('uploads in parts and creates missing directories', function () {
    Http::fake(['*' => Http::response('', 201)]);
    $data = random_bytes(2 * 1024 * 1024 + 100);
    $stream = fopen('php://memory', 'r+');
    fwrite($stream, $data);
    rewind($stream);

    $parts = WebdavUploader::fromConfig()->upload($stream, '2026-12-01-02-00-00.zip', 'My App');

    expect($parts)->toBe(['2026-12-01-02-00-00.zip.part01', '2026-12-01-02-00-00.zip.part02', '2026-12-01-02-00-00.zip.part03']);
    $puts = collect(Http::recorded())->map(fn ($r) => $r[0])->filter(fn (Request $r) => $r->method() === 'PUT')->values();
    expect($puts)->toHaveCount(3)
        ->and($puts[0]->url())->toBe('https://dav.example.test/backups/app/My%20App/2026-12-01-02-00-00.zip.part01')
        ->and(implode('', $puts->map(fn (Request $r) => $r->body())->all()))->toBe($data);
    Http::assertSent(fn (Request $r) => $r->method() === 'MKCOL' && $r->url() === 'https://dav.example.test/backups/');
    Http::assertSent(fn (Request $r) => $r->method() === 'MKCOL' && $r->url() === 'https://dav.example.test/backups/app/');
});

it('uploads the newest backup after a successful run and deletes it locally', function () {
    Storage::fake('backups');
    Storage::disk('backups')->put('My App/2026-12-01-02-00-00.zip', 'zip-content');
    Http::fake(['*' => Http::response('', 201)]);

    event(new BackupWasSuccessful('backups', 'My App'));

    Http::assertSent(fn (Request $r) => $r->method() === 'PUT' && $r->body() === 'zip-content'
        && $r->url() === 'https://dav.example.test/backups/app/my-app-2026-12-01-02-00-00.zip.part01');
    Storage::disk('backups')->assertMissing('My App/2026-12-01-02-00-00.zip');
});

it('keeps the local backup when configured', function () {
    config(['backup-webdav.delete_local_after_upload' => false]);
    Storage::fake('backups');
    Storage::disk('backups')->put('My App/2026-12-01-02-00-00.zip', 'zip-content');
    Http::fake(['*' => Http::response('', 201)]);

    event(new BackupWasSuccessful('backups', 'My App'));

    Storage::disk('backups')->assertExists('My App/2026-12-01-02-00-00.zip');
});

it('keeps the backup, logs and tries again later when the upload fails', function () {
    Storage::fake('backups');
    Storage::disk('backups')->put('My App/2026-12-01-02-00-00.zip', 'zip-content');
    Http::fake(['*' => Http::response('', 507)]);
    Log::spy();

    event(new BackupWasSuccessful('backups', 'My App'));

    Log::shouldHaveReceived('error')->withArgs(fn ($message) => str_contains($message, 'WebDAV upload failed'))->once();
    Storage::disk('backups')->assertExists('My App/2026-12-01-02-00-00.zip');
    expect(BackupRun::sole()->status)->toBe(RunStatus::UploadPending)
        ->and(BackupRun::sole()->next_attempt_at)->not->toBeNull();
});

it('only records the backup without credentials', function () {
    config(['backup-webdav.webdav.url' => null]);
    Http::fake();
    Storage::fake('backups');
    Storage::disk('backups')->put('My App/2026-12-01-02-00-00.zip', 'x');

    event(new BackupWasSuccessful('backups', 'My App'));

    Http::assertNothingSent();
    Storage::disk('backups')->assertExists('My App/2026-12-01-02-00-00.zip');
    expect(BackupRun::sole()->status)->toBe(RunStatus::Completed)->and(BackupRun::sole()->uploaded_at)->toBeNull();
});

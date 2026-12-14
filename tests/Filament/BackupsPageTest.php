<?php

use Agroezinger\BackupWebdav\BackupWebdav;
use Agroezinger\BackupWebdav\Enums\BackupType;
use Agroezinger\BackupWebdav\Enums\RunStatus;
use Agroezinger\BackupWebdav\Enums\RunTrigger;
use Agroezinger\BackupWebdav\Filament\Pages\Backups;
use Agroezinger\BackupWebdav\Models\BackupRun;
use Agroezinger\BackupWebdav\Runs\ProcessLock;
use Agroezinger\BackupWebdav\Runs\RunProcessor;
use Agroezinger\BackupWebdav\Runs\Settings;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;

beforeEach(function () {
    $this->actingAs($this->user());
    BackupWebdav::authorizeUsing(fn () => true);
});

function backupRun(array $attributes = []): BackupRun
{
    return BackupRun::create([
        'trigger' => RunTrigger::Manual, 'type' => BackupType::Full, 'status' => RunStatus::Completed,
        'started_at' => now()->subMinutes(5), 'finished_at' => now()->subMinutes(3), ...$attributes,
    ]);
}

function storedRun(array $attributes = []): BackupRun
{
    Storage::disk('backups')->put('My App/full.zip', 'zip content');

    return backupRun([
        'disk' => 'backups', 'path' => 'My App/full.zip', 'size_bytes' => 11, 'remote_name' => 'my-app-full.zip', ...$attributes,
    ]);
}

function row(string $action, BackupRun $run): TestAction
{
    return TestAction::make($action)->table($run);
}

it('requires one of the gates', function () {
    $this->get('/admin/backups')->assertOk()->assertSee('No backups yet');

    BackupWebdav::authorizeUsing(fn () => false);
    $this->get('/admin/backups')->assertForbidden();
});

it('answers its navigation getters while another panel is current', function () {
    Filament::setCurrentPanel(Filament::getPanel('members'));

    expect(Backups::getNavigationLabel())->toBe('Backups')
        ->and(Backups::getNavigationGroup())->toBe('System')
        ->and(Backups::getNavigationSort())->toBe(40)
        ->and(Backups::canAccess())->toBeTrue()
        ->and(Filament::getPanel('members')->getPages())->not->toContain(Backups::class);
});

it('requests a backup and blocks further ones until it is done', function () {
    $page = Livewire::test(Backups::class)->assertSeeHtml('wire:poll.30s')
        ->callAction('startDatabase')->assertNotified('Backup requested');

    $run = BackupRun::sole();
    expect($run->type)->toBe(BackupType::Database)
        ->and($run->status)->toBe(RunStatus::Requested)
        ->and($run->triggered_by)->toBe('Alex');

    $page->assertSeeHtml('wire:poll.3s')->assertSee('Starts within a minute.')
        ->assertActionDisabled('startFull')->assertActionDisabled('startFiles');

    $run->update(['status' => RunStatus::Completed, 'started_at' => now(), 'finished_at' => now()]);
    $page->call('$refresh')->assertSeeHtml('wire:poll.30s')->assertActionEnabled('startFull');
});

it('does not block new backups while an upload waits for its next attempt', function () {
    storedRun(['status' => RunStatus::UploadPending, 'finished_at' => null, 'next_attempt_at' => now()->addMinutes(15), 'upload_attempts' => 2, 'error' => 'HTTP 502']);

    Livewire::test(Backups::class)->assertActionEnabled('startFull')
        ->assertSee('Upload interrupted. Attempt 3')->assertSeeHtml('bw-step bw-paused')->assertSee('HTTP 502')
        ->assertActionHidden(row('deleteLocal', BackupRun::sole()));
});

it('shows the exact progress of an upload', function () {
    app(ProcessLock::class)->acquire();
    storedRun([
        'status' => RunStatus::Uploading, 'finished_at' => null, 'size_bytes' => 300 * 1024 * 1024,
        'chunk_bytes' => 50 * 1024 * 1024, 'parts_total' => 6, 'parts_done' => 3,
        'phases' => [
            'preparing' => now()->subSeconds(95)->toIso8601String(), 'dumping' => now()->subSeconds(90)->toIso8601String(),
            'zipping' => now()->subSeconds(72)->toIso8601String(), 'storing' => now()->subSeconds(20)->toIso8601String(),
            'upload_pending' => now()->subSeconds(10)->toIso8601String(),
        ],
    ]);

    Livewire::test(Backups::class)
        ->assertSeeInOrder(['Database', 'done', '0:23 min', 'Zip', 'done', '1:02 min', '300 MB', 'Upload', 'running', 'Part 4 of 6', '50% · 150 MB'])
        ->assertSeeHtml('aria-valuenow="50"');
});

it('says so when the cron does not pick up a request', function () {
    BackupWebdav::request();
    $page = Livewire::test(Backups::class)->assertDontSee('probably not running');

    $this->travel(5)->minutes();
    $page->call('$refresh')->assertSee('probably not running');
});

it('says so when the process of a running backup died', function () {
    backupRun(['status' => RunStatus::Zipping, 'finished_at' => null, 'phases' => ['zipping' => now()->toIso8601String()]]);

    Livewire::test(Backups::class)->assertSee('The process ended unexpectedly');
});

it('warns when the last complete backup is too old', function () {
    backupRun(['started_at' => now()->subHours(30), 'uploaded_at' => now()->subHours(30)]);
    $page = Livewire::test(Backups::class)->assertSee('No complete backup for more than 26 hours');

    app(Settings::class)->set('stale_alert_hours', 48);
    $page->call('$refresh')->assertDontSee('No complete backup for more than');
});

it('shows the failed step and the error in the details', function () {
    $run = backupRun([
        'status' => RunStatus::Aborted, 'failed_phase' => RunStatus::Zipping, 'error' => 'The process ended unexpectedly.',
        'phases' => ['dumping' => now()->subMinutes(5)->toIso8601String(), 'zipping' => now()->subMinutes(4)->toIso8601String()],
    ]);

    Livewire::test(Backups::class)->mountAction(row('details', $run))
        ->assertMountedActionModalSee(['Aborted', 'The process ended unexpectedly.', '1:00 min', 'failed']);
});

it('downloads a local archive only with the gate and while it exists', function () {
    $run = storedRun();
    $url = "/admin/backup-archives/{$run->id}";

    Livewire::test(Backups::class)->assertActionHasUrl(row('download', $run), url($url));
    $response = $this->get($url)->assertOk()->assertDownload('full.zip');
    expect($response->streamedContent())->toBe('zip content');

    Gate::define('download-backup', fn () => false);
    $this->get($url)->assertForbidden();
    Livewire::test(Backups::class)->assertActionHidden(row('download', $run));

    Gate::define('download-backup', fn () => true);
    Storage::disk('backups')->delete($run->path);
    $this->get($url)->assertNotFound();
});

it('does not serve downloads to guests', function () {
    $run = storedRun();
    auth()->logout();

    $this->get("/admin/backup-archives/{$run->id}")->assertRedirect('/admin/login');
});

it('deletes a local archive', function () {
    $run = storedRun();

    Gate::define('delete-backup', fn () => false);
    Livewire::test(Backups::class)->assertActionHidden(row('deleteLocal', $run));

    Gate::define('delete-backup', fn () => true);
    Livewire::test(Backups::class)->callAction(row('deleteLocal', $run));

    expect(Storage::disk('backups')->exists($run->path))->toBeFalse()
        ->and($run->refresh()->local_deleted_at)->not->toBeNull();
});

it('retries a failed upload', function () {
    $run = storedRun(['status' => RunStatus::Failed, 'failed_phase' => RunStatus::Uploading, 'error' => 'HTTP 507', 'parts_total' => 3, 'parts_done' => 1]);

    Livewire::test(Backups::class)->callAction(row('retryUpload', $run));
    expect($run->refresh()->status)->toBe(RunStatus::UploadPending)->and($run->parts_done)->toBe(1);

    $run->update(['status' => RunStatus::Failed]);
    Storage::disk('backups')->delete($run->path);
    Livewire::test(Backups::class)->callAction(row('retryUpload', $run))->assertNotified('The zip is no longer on the server.');
    expect($run->refresh()->status)->toBe(RunStatus::Failed);
});

it('saves only settings that differ from the config', function () {
    $page = Livewire::test(Backups::class)->mountAction('settings')
        ->assertActionDataSet(['upload_enabled' => true, 'keep_local' => null, 'stale_alert_hours' => 26])
        ->setActionData(['keep_local' => 2, 'stale_alert_enabled' => false])
        ->callMountedAction()->assertHasNoActionErrors();

    $settings = app(Settings::class);
    expect($settings->keepLocal())->toBe(2)->and($settings->staleAlertEnabled())->toBeFalse()
        ->and(DB::table('backup_webdav_settings')->pluck('key')->sort()->values()->all())->toBe(['keep_local', 'stale_alert_enabled']);

    $page->callAction('settings', ['stale_alert_hours' => 0])->assertHasActionErrors(['stale_alert_hours'])->unmountAction();
    $page->callAction('settings', ['keep_local' => null, 'stale_alert_enabled' => true, 'stale_alert_hours' => 26]);
    expect(DB::table('backup_webdav_settings')->count())->toBe(0);

    Gate::define('delete-backup', fn () => false);
    Livewire::test(Backups::class)->assertActionHidden('settings');
});

it('explains missing tables instead of failing', function () {
    Schema::drop('backup_webdav_runs');

    $this->get('/admin/backups')->assertOk()->assertSee('php artisan migrate');
});

it('shows a real backup from the button to the finished upload', function () {
    $this->startWebdav();
    file_put_contents($this->workDir.'/source/data.bin', random_bytes(1_500_000));

    $page = Livewire::test(Backups::class)->callAction('startFiles');
    app(RunProcessor::class)->process();

    $page->call('$refresh')->assertSee('Completed')->assertSee('WebDAV')->assertSee('1.4 MB');
    expect(BackupRun::sole()->phases)->toHaveKeys(['preparing', 'zipping', 'storing', 'upload_pending', 'uploading', 'completed']);
});

it('has the same texts in both languages', function () {
    $keys = fn (string $locale) => array_keys(Arr::dot(require __DIR__."/../../resources/lang/{$locale}/filament.php"));

    expect($keys('de'))->toBe($keys('en'));
});

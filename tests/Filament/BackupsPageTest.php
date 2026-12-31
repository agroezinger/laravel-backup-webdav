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
use Carbon\CarbonImmutable;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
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

it('works with immutable dates', function () {
    Date::use(CarbonImmutable::class);
    storedRun(['uploaded_at' => now(), 'started_at' => now()->subDays(3)]);

    try {
        $this->get('/admin/backups')->assertOk()->assertSee('Completed');
        $this->artisan('backup-webdav:check')->assertSuccessful();
    } finally {
        Date::useDefault();
    }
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

it('takes an optional comment and shows it in the history and the details', function () {
    Livewire::test(Backups::class)
        ->callAction('startFull', ['comment' => '  Full backup before the update to 2.0  '])->assertHasNoActionErrors();

    $run = BackupRun::sole();
    expect($run->comment)->toBe('Full backup before the update to 2.0');

    $run->update(['status' => RunStatus::Completed, 'started_at' => now(), 'finished_at' => now()]);
    Livewire::test(Backups::class)->assertSee('Full backup before the update to 2.0');
    Livewire::test(Backups::class)->mountAction(row('details', $run))
        ->assertMountedActionModalSee(['Comment', 'Full backup before the update to 2.0']);

    Livewire::test(Backups::class)->callAction('startFiles')->assertHasNoActionErrors();
    expect(BackupRun::query()->latest('id')->first()->comment)->toBeNull();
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

it('has the same texts in both languages', function (string $file) {
    $texts = fn (string $locale) => Arr::dot(require __DIR__."/../../resources/lang/{$locale}/{$file}.php");
    $placeholders = fn (string $text) => Str::matchAll('/:[a-z]+/', $text)->unique()->sort()->values()->all();

    expect(array_keys($texts('de')))->toBe(array_keys($texts('en')));
    foreach ($texts('en') as $key => $text) {
        expect($placeholders($texts('de')[$key]))->toBe($placeholders($text), $key);
    }
})->with(['filament', 'messages']);

it('configures the rotation and refuses to keep nothing', function () {
    $keep = fn (int|string|null $count) => array_fill_keys(['rotation_daily', 'rotation_weekly', 'rotation_monthly', 'rotation_quarterly', 'rotation_yearly'], $count);
    $settings = app(Settings::class);

    Livewire::test(Backups::class)->mountAction('settings')
        ->assertActionDataSet(['rotation_enabled' => false, 'rotation_daily' => 7])
        ->setActionData(['rotation_enabled' => true])->assertMountedActionModalSee('Quarterly')
        ->setActionData($keep(0))
        ->callMountedAction()->assertHasActionErrors(['rotation_daily'])
        ->setActionData([...$keep(null), 'rotation_monthly' => 12])
        ->callMountedAction()->assertHasNoActionErrors();

    expect($settings->rotationEnabled())->toBeTrue()
        ->and($settings->rotationKeep())->toBe(['daily' => 0, 'weekly' => 0, 'monthly' => 12, 'quarterly' => 0, 'yearly' => 0]);

    // Switched off: the numbers are hidden but not lost
    Livewire::test(Backups::class)->callAction('settings', ['rotation_enabled' => false])->assertHasNoActionErrors();
    expect($settings->rotationEnabled())->toBeFalse()->and($settings->rotationKeep()['monthly'])->toBe(12);
});

it('shows the directory of a rotated backup and that an expired one is gone', function () {
    $run = storedRun(['uploaded_at' => now(), 'local_deleted_at' => now(), 'parts_total' => 1, 'parts_done' => 1, 'remote_folder' => 'weekly']);
    Livewire::test(Backups::class)->mountAction(row('details', $run))
        ->assertMountedActionModalSee('weekly/my-app-full.zip.part01');

    $run->update(['remote_deleted_at' => now()]);
    Livewire::test(Backups::class)->assertSee('Deleted')->mountAction(row('details', $run))
        ->assertMountedActionModalDontSee('my-app-full.zip.part01');
});

it('takes the connection from the form, stores the password encrypted and never shows it', function () {
    $this->startWebdav();
    $url = config('backup-webdav.webdav.url');
    config(['backup-webdav.webdav.url' => null, 'backup-webdav.webdav.username' => null, 'backup-webdav.webdav.password' => null]);
    $form = ['webdav_url' => $url, 'webdav_username' => 'u', 'webdav_directory' => '/new/place'];

    Livewire::test(Backups::class)->mountAction('settings')->setActionData($form)
        ->callMountedAction()->assertHasActionErrors(['webdav_password' => 'required'])
        ->setActionData(['webdav_password' => 'p'])
        ->callMountedAction()->assertHasNoActionErrors();

    $stored = DB::table('backup_webdav_settings')->where('key', 'webdav_password')->value('value');
    expect(json_decode($stored, true))->toHaveKeys(['env', 'secret'])
        ->and(json_decode($stored, true)['secret'])->not->toBe('p')
        ->and(app(Settings::class)->webdav())->toMatchArray(['url' => $url, 'username' => 'u', 'password' => 'p', 'directory' => '/new/place'])
        ->and(app(Settings::class)->all())->not->toHaveKey('webdav_password');

    // Saving again without the password keeps it
    Livewire::test(Backups::class)->mountAction('settings')->assertActionDataSet(['webdav_password' => null])
        ->callMountedAction()->assertHasNoActionErrors();
    expect(app(Settings::class)->webdav()['password'])->toBe('p');

    file_put_contents($this->workDir.'/source/data.bin', 'x');
    BackupWebdav::request(BackupType::Files);
    app(RunProcessor::class)->process();
    expect(glob($this->workDir.'/dav/new/place/*.part01'))->toHaveCount(1);
});

it('asks for the password again when address or user change', function (array $change) {
    Http::fake();
    Livewire::test(Backups::class)->mountAction('settings')->setActionData($change)
        ->callAction(TestAction::make('testConnection')->schemaComponent())->assertNotified('Please enter address, user name and password.')
        ->callMountedAction()->assertHasActionErrors(['webdav_password' => 'required']);
    Http::assertNothingSent();
})->with([[['webdav_url' => 'https://evil.example.test']], [['webdav_username' => 'other']]]);

it('tests the connection without leaving anything behind', function () {
    $this->startWebdav();
    $test = TestAction::make('testConnection')->schemaComponent();

    $page = Livewire::test(Backups::class)->mountAction('settings')->callAction($test)->assertNotified('The connection works');
    expect((new Filesystem)->allFiles($this->workDir.'/dav/backups'))->toHaveCount(0)
        ->and(glob($this->workDir.'/dav/backups/app/*'))->toBe([]);

    touch($this->workDir.'/dav/fail-MOVE');
    $page->callAction($test)->assertNotified('The connection failed');
    expect(glob($this->workDir.'/dav/backups/app/*'))->toBe([]);

    $page->setActionData(['webdav_password' => 'wrong'])->callAction($test)->assertNotified('The connection failed');
});

it('needs nothing but Filament for the page, no Flux', function () {
    foreach ((new Filesystem)->allFiles([__DIR__.'/../../src', __DIR__.'/../../resources']) as $file) {
        expect(preg_match('~<flux:|\bFlux\\\\|@flux~', $file->getContents()))->toBe(0, $file->getPathname());
    }
});

it('lists what is on the WebDAV server, by directory', function () {
    $this->startWebdav();
    $root = $this->workDir.'/dav/backups/app';
    foreach (['my-app-2026-12-15', 'daily/2026-12-14/my-app-2026-12-14', 'monthly/2026-10-25/my-app-database-2026-10-25'] as $path) {
        (new Filesystem)->ensureDirectoryExists(dirname("{$root}/{$path}"));
        file_put_contents("{$root}/{$path}-01-00-00.zip.part01", str_repeat('x', 2048));
        file_put_contents("{$root}/{$path}-01-00-00.zip.part02", str_repeat('x', 1024));
    }
    unlink($root.'/daily/2026-12-14/my-app-2026-12-14-01-00-00.zip.part01');
    file_put_contents($root.'/private.txt', 'x');

    Livewire::test(Backups::class)
        ->assertSee('On the WebDAV server')->assertSee('Loading')
        ->call('loadRemote')
        ->assertSeeHtmlInOrder(['Not sorted', '3 KB · 2 parts', 'Daily', 'daily/2026-12-14/', 'incomplete', 'Monthly', 'monthly/2026-10-25/', 'Database only'])
        ->assertDontSee('private.txt');

    touch($this->workDir.'/dav/fail-PROPFIND');
    Livewire::test(Backups::class)->call('loadRemote')->assertOk()->assertSee('could not be read');
});

it('hides the list without a WebDAV server', function () {
    config(['backup-webdav.webdav.url' => null]);
    Livewire::test(Backups::class)->call('loadRemote')->assertDontSee('On the WebDAV server');
});

it('protects a new backup from the start dialog', function (array $data, ?string $stored) {
    $this->travelTo('2026-12-31 12:00:00');
    Livewire::test(Backups::class)->callAction('startFull', $data)->assertHasNoActionErrors();

    expect(BackupRun::sole()->protection)->toBe($stored);
})->with([
    'none' => [[], null],
    'days' => [['protection' => 'days', 'protection_days' => 14], '2027-01-14'],
    'forever' => [['protection' => 'forever'], 'forever'],
]);

it('rejects an invalid number of days', function (mixed $days) {
    Livewire::test(Backups::class)->callAction('startFull', ['protection' => 'days', 'protection_days' => $days])->assertHasActionErrors(['protection_days']);
    expect(BackupRun::query()->exists())->toBeFalse();
})->with([0, -1, 99999, null]);

it('changes the protection in the history', function () {
    $run = storedRun();
    Livewire::test(Backups::class)->callAction(row('protect', $run), ['protection' => 'forever'])->assertNotified('Never deleted')
        ->assertSee('Never deleted')
        ->assertActionHidden(row('deleteLocal', $run)); // the only copy
    expect($run->refresh()->isProtected())->toBeTrue();

    Livewire::test(Backups::class)->callAction(row('protect', $run), ['protection' => 'none']);
    expect($run->refresh()->isProtected())->toBeFalse();

    Gate::define('delete-backup', fn () => false);
    Livewire::test(Backups::class)->assertActionHidden(row('protect', $run));
});

it('protects a WebDAV backup that is not in the history, and nothing else', function () {
    $this->startWebdav();
    $dir = $this->workDir.'/dav/backups/app/daily/2026-12-14';
    (new Filesystem)->ensureDirectoryExists($dir);
    file_put_contents($dir.'/my-app-2026-12-14-01-00-00.zip.part01', 'x');
    $protect = fn (string $name) => TestAction::make('protectRemote')->arguments(['archive' => $name]);

    Livewire::test(Backups::class)->call('loadRemote')->callAction($protect('my-app-2020-01-01-01-00-00.zip'), ['protection' => 'forever']);
    expect(BackupRun::query()->exists())->toBeFalse();

    Livewire::test(Backups::class)->call('loadRemote')->assertSee('Protection')
        ->callAction($protect('my-app-2026-12-14-01-00-00.zip'), ['protection' => 'forever'])
        ->call('loadRemote')->assertSee('Never deleted');
    $run = BackupRun::sole();
    expect($run->remote_name)->toBe('my-app-2026-12-14-01-00-00.zip')->and($run->isProtected())->toBeTrue()
        ->and($run->hasRemoteArchive())->toBeTrue()->and($run->hasLocalArchive())->toBeFalse();

    Gate::define('delete-backup', fn () => false);
    Livewire::test(Backups::class)->call('loadRemote')->assertActionHidden($protect('my-app-2026-12-14-01-00-00.zip'));
});

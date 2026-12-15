<?php

use Agroezinger\BackupWebdav\BackupWebdav;
use Agroezinger\BackupWebdav\Filament\Pages\Backups;
use Agroezinger\BackupWebdav\Filament\Pages\BackupSettings;
use Agroezinger\BackupWebdav\Runs\Settings;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Livewire\Livewire;

beforeEach(function () {
    $this->actingAs($this->user());
    BackupWebdav::authorizeUsing(fn () => true);
    Filament::setCurrentPanel(Filament::getPanel('legacy'));
});

it('adds only the settings page, so another backup page can stay', function () {
    $pages = Filament::getPanel('legacy')->getPages();

    expect($pages)->toContain(BackupSettings::class)->not->toContain(Backups::class)
        ->and(Filament::getPanel('admin')->getPages())->not->toContain(BackupSettings::class)
        ->and(BackupSettings::getNavigationGroup())->toBe('Tools')
        ->and(Backups::getNavigationGroup())->toBe('System')
        ->and(Route::has('filament.legacy.pages.backups'))->toBeFalse()
        ->and(Route::has('filament.legacy.backup-webdav.download'))->toBeFalse();

    $this->get('/legacy/backup-settings')->assertOk()->assertSee('Backup settings')->assertSee('Last complete backup: none yet');
    $this->get('/legacy/backups')->assertNotFound();
});

it('saves the settings and forgets the typed password', function () {
    Livewire::test(BackupSettings::class)
        ->assertSchemaStateSet(['webdav_username' => 'u', 'rotation_enabled' => false])
        ->fillForm(['webdav_url' => 'https://new.example.test'])
        ->call('save')->assertHasFormErrors(['webdav_password' => 'required'])
        ->fillForm(['webdav_password' => 'secret', 'rotation_enabled' => true, 'rotation_yearly' => 5])
        ->call('save')->assertHasNoFormErrors()->assertNotified('Settings saved')
        ->assertSet('data.webdav_password', null);

    $settings = app(Settings::class);
    expect($settings->webdav())->toMatchArray(['url' => 'https://new.example.test', 'password' => 'secret'])
        ->and($settings->rotationKeep()['yearly'])->toBe(5);
});

it('tests the connection', function () {
    $this->startWebdav();

    Livewire::test(BackupSettings::class)->callAction(TestAction::make('testConnection')->schemaComponent())
        ->assertNotified('The connection works');
});

it('needs both gates, also when saving', function () {
    $page = Livewire::test(BackupSettings::class);
    Gate::define('delete-backup', fn () => false);

    $page->call('save')->assertForbidden();
    $this->get('/legacy/backup-settings')->assertForbidden();
});

it('explains missing tables', function () {
    Schema::drop('backup_webdav_settings');

    $this->get('/legacy/backup-settings')->assertOk()->assertSee('php artisan migrate');
});

<?php

namespace Agroezinger\BackupWebdav\Filament;

use Agroezinger\BackupWebdav\Filament\Http\DownloadArchiveController;
use Agroezinger\BackupWebdav\Filament\Pages\Backups;
use Agroezinger\BackupWebdav\Filament\Pages\BackupSettings;
use BackedEnum;
use Closure;
use Filament\Contracts\Plugin;
use Filament\Panel;
use Illuminate\Support\Facades\Route;
use UnitEnum;

/**
 * Adds the backup page to a Filament panel. Access is decided by the create-backup, download-backup and delete-backup
 * gates, see BackupWebdav::authorizeUsing().
 */
final class BackupWebdavPlugin implements Plugin
{
    /** @var class-string<Backups> */
    private string $page = Backups::class;

    private bool $settingsOnly = false;

    /** @var array<string, mixed> */
    private array $navigation = [];

    public static function make(): static
    {
        return app(self::class);
    }

    public function getId(): string
    {
        return 'backup-webdav';
    }

    public function register(Panel $panel): void
    {
        $page = $this->settingsOnly ? BackupSettings::class : $this->page;

        // Stored on the page: its static getters are also called while another panel is current, where
        // filament('backup-webdav') would fail
        $page::configureNavigation($this->navigation);
        $panel->pages([$page]);

        if ($this->settingsOnly) {
            return;
        }

        $panel->authenticatedRoutes(
            fn () => Route::get('backup-archives/{run}', DownloadArchiveController::class)
                ->whereNumber('run')->name('backup-webdav.download'),
        );
    }

    public function boot(Panel $panel): void {}

    /**
     * Only a page with the settings, next to another backup page such as shuvroroy/filament-spatie-laravel-backup.
     * usingPage() has no effect then.
     */
    public function settingsOnly(bool $condition = true): static
    {
        $this->settingsOnly = $condition;

        return $this;
    }

    /** @param  class-string<Backups>  $page  your own subclass, outside of the panel's discoverPages() directory */
    public function usingPage(string $page): static
    {
        $this->page = $page;

        return $this;
    }

    public function navigationGroup(string|UnitEnum|Closure|null $group): static
    {
        $this->navigation['group'] = $group;

        return $this;
    }

    public function navigationSort(int|Closure|null $sort): static
    {
        $this->navigation['sort'] = $sort;

        return $this;
    }

    public function navigationIcon(string|BackedEnum|Closure|null $icon): static
    {
        $this->navigation['icon'] = $icon;

        return $this;
    }

    public function navigationLabel(string|Closure|null $label): static
    {
        $this->navigation['label'] = $label;

        return $this;
    }
}

<?php

namespace Agroezinger\BackupWebdav\Filament\Pages;

use Agroezinger\BackupWebdav\Filament\Concerns\ConfiguresNavigation;
use Agroezinger\BackupWebdav\Filament\Concerns\ManagesSettings;
use Agroezinger\BackupWebdav\Filament\RunPresenter;
use Agroezinger\BackupWebdav\Runs\Settings;
use Agroezinger\BackupWebdav\Runs\StaleAlert;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Pages\Page;
use Filament\Schemas\Components\Actions;
use Filament\Schemas\Components\EmbeddedSchema;
use Filament\Schemas\Components\Form;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Illuminate\Contracts\Support\Htmlable;

/**
 * The settings on a page of their own, see BackupWebdavPlugin::settingsOnly().
 *
 * @property-read Schema $form
 */
class BackupSettings extends Page
{
    use ConfiguresNavigation;
    use ManagesSettings;

    protected string $view = 'backup-webdav::filament.settings';

    protected static ?string $slug = 'backup-settings';

    /** @var array<string, mixed>|null */
    public ?array $data = [];

    public static function canAccess(): bool
    {
        return self::canManageSettings();
    }

    public static function getNavigationLabel(): string
    {
        return value(self::$navigation['label'] ?? null) ?? __('backup-webdav::filament.settings.page_title');
    }

    public static function getNavigationIcon(): string|BackedEnum|Htmlable|null
    {
        return value(self::$navigation['icon'] ?? Heroicon::OutlinedCog6Tooth);
    }

    public function getTitle(): string|Htmlable
    {
        return static::getNavigationLabel();
    }

    public function getSubheading(): string|Htmlable|null
    {
        return $this->isInstalled() ? __('backup-webdav::filament.settings.last', [
            'time' => RunPresenter::time(app(StaleAlert::class)->lastComplete()),
        ]) : null;
    }

    public function mount(): void
    {
        $this->form->fill(app(Settings::class)->all());
    }

    public function form(Schema $schema): Schema
    {
        return $schema->components($this->settingsSchema())->statePath('data');
    }

    public function content(Schema $schema): Schema
    {
        return $schema->components([
            Form::make([EmbeddedSchema::make('form')])->id('form')->livewireSubmitHandler('save')->footer([
                Actions::make([
                    Action::make('save')->label(__('backup-webdav::filament.settings.save'))->submit('save')->keyBindings(['mod+s']),
                ]),
            ]),
        ]);
    }

    public function save(): void
    {
        abort_unless(static::canAccess(), 403); // the gates may have changed since the page was opened

        $this->saveSettings($this->form->getState());
        $this->form->fill(app(Settings::class)->all()); // without the password
    }

    protected function getViewData(): array
    {
        return ['installed' => $this->isInstalled()];
    }
}

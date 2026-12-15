<?php

namespace Agroezinger\BackupWebdav\Tests;

use Agroezinger\BackupWebdav\Filament\BackupWebdavPlugin;
use BladeUI\Heroicons\BladeHeroiconsServiceProvider;
use BladeUI\Icons\BladeIconsServiceProvider;
use Filament\Actions\ActionsServiceProvider;
use Filament\Facades\Filament;
use Filament\FilamentServiceProvider;
use Filament\Forms\FormsServiceProvider;
use Filament\Http\Middleware\Authenticate;
use Filament\Infolists\InfolistsServiceProvider;
use Filament\Models\Contracts\FilamentUser;
use Filament\Notifications\NotificationsServiceProvider;
use Filament\Panel;
use Filament\QueryBuilder\QueryBuilderServiceProvider;
use Filament\Schemas\SchemasServiceProvider;
use Filament\Support\SupportServiceProvider;
use Filament\Tables\TablesServiceProvider;
use Filament\Widgets\WidgetsServiceProvider;
use Illuminate\Foundation\Auth\User;
use Illuminate\Support\ServiceProvider;
use Kirschbaum\PowerJoins\PowerJoinsServiceProvider;
use Livewire\LivewireServiceProvider;

/** The backup page belongs to `admin` only, `legacy` has just the settings. */
abstract class FilamentTestCase extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Filament::setCurrentPanel(Filament::getPanel('admin'));
    }

    protected function getPackageProviders($app): array
    {
        return [
            ...parent::getPackageProviders($app),
            LivewireServiceProvider::class,
            BladeIconsServiceProvider::class,
            BladeHeroiconsServiceProvider::class,
            PowerJoinsServiceProvider::class,
            SupportServiceProvider::class,
            ActionsServiceProvider::class,
            SchemasServiceProvider::class,
            FormsServiceProvider::class,
            InfolistsServiceProvider::class,
            NotificationsServiceProvider::class,
            TablesServiceProvider::class,
            QueryBuilderServiceProvider::class,
            WidgetsServiceProvider::class,
            FilamentServiceProvider::class,
            PanelsProvider::class,
        ];
    }

    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);

        $app['config']->set('app.key', 'base64:'.base64_encode(str_repeat('a', 32)));
        $app['config']->set('session.driver', 'array');
    }

    public function user(string $name = 'Alex'): User
    {
        return (new PanelUser)->forceFill(['id' => 1, 'name' => $name]);
    }
}

final class PanelsProvider extends ServiceProvider
{
    public function register(): void
    {
        Filament::registerPanel(fn () => $this->panel('admin')->default()
            ->plugin(BackupWebdavPlugin::make()->navigationGroup('System')->navigationSort(40)));
        Filament::registerPanel(fn () => $this->panel('members'));
        Filament::registerPanel(fn () => $this->panel('legacy')->plugin(BackupWebdavPlugin::make()->settingsOnly()->navigationGroup('Tools')));
    }

    private function panel(string $id): Panel
    {
        return Panel::make()->id($id)->path($id)->login()
            ->middleware(['web'])->authMiddleware([Authenticate::class]);
    }
}

final class PanelUser extends User implements FilamentUser
{
    public function canAccessPanel(Panel $panel): bool
    {
        return true;
    }
}

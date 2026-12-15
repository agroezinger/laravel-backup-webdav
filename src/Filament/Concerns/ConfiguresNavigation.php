<?php

namespace Agroezinger\BackupWebdav\Filament\Concerns;

use UnitEnum;

trait ConfiguresNavigation
{
    /** @var array<string, mixed> set by the plugin */
    private static array $navigation = [];

    /** @param  array<string, mixed>  $navigation */
    public static function configureNavigation(array $navigation): void
    {
        self::$navigation = $navigation;
    }

    public static function getNavigationGroup(): string|UnitEnum|null
    {
        return value(self::$navigation['group'] ?? null);
    }

    public static function getNavigationSort(): ?int
    {
        return value(self::$navigation['sort'] ?? null);
    }
}

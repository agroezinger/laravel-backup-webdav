<?php

namespace Agroezinger\BackupWebdav\Enums;

enum BackupType: string
{
    case Full = 'full';
    case Database = 'database';
    case Files = 'files';

    /** @return array<string, bool> options for `backup:run` */
    public function commandOptions(): array
    {
        return match ($this) {
            self::Full => [],
            self::Database => ['--only-db' => true],
            self::Files => ['--only-files' => true],
        };
    }
}

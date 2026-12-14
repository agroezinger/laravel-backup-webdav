<?php

namespace Agroezinger\BackupWebdav\Commands;

use Agroezinger\BackupWebdav\Runs\StaleAlert;
use Illuminate\Console\Command;

class CheckCommand extends Command
{
    protected $signature = 'backup-webdav:check';

    protected $description = 'Mail when the last complete backup is too old (scheduled hourly)';

    public function handle(StaleAlert $alert): int
    {
        $alert->check();

        return self::SUCCESS;
    }
}

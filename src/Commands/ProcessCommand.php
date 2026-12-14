<?php

namespace Agroezinger\BackupWebdav\Commands;

use Agroezinger\BackupWebdav\Runs\RunProcessor;
use Illuminate\Console\Command;

class ProcessCommand extends Command
{
    protected $signature = 'backup-webdav:process';

    protected $description = 'Run requested backups and continue interrupted uploads (scheduled every minute)';

    public function handle(RunProcessor $processor): int
    {
        if (! $processor->process()) {
            $this->info('Another process is already working on a backup.');
        }

        return self::SUCCESS;
    }
}

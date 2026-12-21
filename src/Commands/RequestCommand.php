<?php

namespace Agroezinger\BackupWebdav\Commands;

use Agroezinger\BackupWebdav\BackupWebdav;
use Agroezinger\BackupWebdav\Enums\BackupType;
use Agroezinger\BackupWebdav\Enums\RunTrigger;
use Illuminate\Console\Command;

class RequestCommand extends Command
{
    protected $signature = 'backup-webdav:request {--type=full : full, database or files} {--comment= : why, e.g. "Before the update to 2.0"; also put into the zip}';

    protected $description = 'Request a backup; backup-webdav:process runs it within a minute';

    public function handle(): int
    {
        $type = BackupType::tryFrom((string) $this->option('type'));
        if ($type === null) {
            $this->error('Unknown type, use full, database or files.');

            return self::FAILURE;
        }

        BackupWebdav::request($type, RunTrigger::Schedule, comment: $this->option('comment'));

        return self::SUCCESS;
    }
}

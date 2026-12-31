<?php

namespace Agroezinger\BackupWebdav\Commands;

use Agroezinger\BackupWebdav\BackupWebdav;
use Agroezinger\BackupWebdav\Enums\BackupType;
use Agroezinger\BackupWebdav\Enums\RunTrigger;
use Agroezinger\BackupWebdav\Rotation\Protection;
use Illuminate\Console\Command;

class RequestCommand extends Command
{
    protected $signature = 'backup-webdav:request {--type=full : full, database or files} {--comment= : why, e.g. "Before the update to 2.0"; also put into the zip} {--keep= : keep it out of the rotation: "forever" or a number of days}';

    protected $description = 'Request a backup; backup-webdav:process runs it within a minute';

    public function handle(): int
    {
        $type = BackupType::tryFrom((string) $this->option('type'));
        if ($type === null) {
            $this->error('Unknown type, use full, database or files.');

            return self::FAILURE;
        }

        $keep = $this->option('keep');
        if ($keep !== null && $keep !== 'forever' && (! ctype_digit((string) $keep) || (int) $keep < 1 || (int) $keep > Protection::MAX_DAYS)) {
            $this->error('--keep must be "forever" or a number of days from 1 to '.Protection::MAX_DAYS.'.');

            return self::FAILURE;
        }

        BackupWebdav::request($type, RunTrigger::Schedule, comment: $this->option('comment'), protection: match ($keep) {
            null => null,
            'forever' => Protection::forever(),
            default => Protection::days((int) $keep),
        });

        return self::SUCCESS;
    }
}

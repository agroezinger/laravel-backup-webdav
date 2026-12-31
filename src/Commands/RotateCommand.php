<?php

namespace Agroezinger\BackupWebdav\Commands;

use Agroezinger\BackupWebdav\Rotation\RemoteRotation;
use Agroezinger\BackupWebdav\Rotation\RotationStep;
use Agroezinger\BackupWebdav\Runs\ProcessLock;
use Agroezinger\BackupWebdav\Runs\Settings;
use Agroezinger\BackupWebdav\WebdavUploader;
use Illuminate\Console\Command;
use Throwable;

class RotateCommand extends Command
{
    protected $signature = 'backup-webdav:rotate {--dry-run : Only show what would be moved and deleted}';

    protected $description = 'Sort the archives on the WebDAV server into daily, weekly, … and delete expired ones (runs after every upload)';

    public function handle(RemoteRotation $rotation, ProcessLock $lock, Settings $settings): int
    {
        $dryRun = (bool) $this->option('dry-run');

        // The dry run also works before the rotation is switched on
        if (! WebdavUploader::fromConfig()->isConfigured() || array_sum($settings->rotationKeep()) === 0 || (! $dryRun && ! $rotation->isActive())) {
            $this->error('The rotation is switched off or not configured, see config/backup-webdav.php.');

            return self::FAILURE;
        }

        if (! $dryRun && ! $lock->acquire()) {
            $this->error('Another process is working on a backup.');

            return self::FAILURE;
        }

        try {
            $steps = $dryRun ? $rotation->plan() : $rotation->run();
        } catch (Throwable $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        } finally {
            if (! $dryRun) {
                $lock->release();
            }
        }

        $this->table(['Archive', 'From', 'To', 'Action'], array_map(fn (RotationStep $step) => [
            $step->archive->name,
            implode(', ', array_map(fn (string $folder) => "/{$folder}", $step->archive->directories())),
            $step->folder() ? "/{$step->folder()}" : '–',
            $step->action(),
        ], $steps));

        if ($dryRun) {
            $this->info('Dry run: nothing was changed.');
        }

        return self::SUCCESS;
    }
}

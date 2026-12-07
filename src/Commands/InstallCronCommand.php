<?php

namespace Agroezinger\BackupWebdav\Commands;

use Illuminate\Console\Command;
use Illuminate\Filesystem\Filesystem;

class InstallCronCommand extends Command
{
    protected $signature = 'backup-webdav:install-cron
        {--php=/usr/bin/php : CLI PHP binary on the server (e.g. /usr/bin/php85 on All-Inkl)}
        {--force : Overwrite an existing public/cron.php}';

    protected $description = 'Create public/cron.php, a web cron entry point that runs the scheduler (shared hosting)';

    public function handle(Filesystem $files): int
    {
        $target = public_path('cron.php');

        if ($files->exists($target) && ! $this->option('force')) {
            $this->error('public/cron.php already exists – use --force to overwrite it.');

            return self::FAILURE;
        }

        $stub = $files->get(__DIR__.'/../../stubs/cron.php');
        $files->put($target, str_replace('{{ php_binary }}', addslashes((string) $this->option('php')), $stub));

        $this->info('Created public/cron.php.');
        $this->line('Next: call https://your-domain/cron.php every minute from the host\'s cron and set');
        $this->line('BACKUP_WEBDAV_SCHEDULE_MODE=url-cron so missed calls are caught up.');

        return self::SUCCESS;
    }
}

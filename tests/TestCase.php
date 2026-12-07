<?php

namespace Agroezinger\BackupWebdav\Tests;

use Agroezinger\BackupWebdav\BackupWebdavServiceProvider;
use Orchestra\Testbench\TestCase as Orchestra;
use Spatie\Backup\BackupServiceProvider;

abstract class TestCase extends Orchestra
{
    protected function getPackageProviders($app): array
    {
        return [BackupServiceProvider::class, BackupWebdavServiceProvider::class];
    }

    protected function defineEnvironment($app): void
    {
        $app['config']->set('cache.default', 'array');
        $app['config']->set('backup-webdav.webdav', [
            'url' => 'https://dav.example.test', 'username' => 'u', 'password' => 'p',
            'directory' => '/backups/app', 'chunk_mb' => 1, 'timeout' => 10, 'retries' => 2, 'retry_delay_ms' => 0,
        ]);
    }
}

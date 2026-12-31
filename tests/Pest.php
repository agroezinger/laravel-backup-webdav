<?php

use Agroezinger\BackupWebdav\Tests\FilamentTestCase;
use Agroezinger\BackupWebdav\Tests\TestCase;
use Illuminate\Filesystem\Filesystem;

uses(TestCase::class)->in('Feature');
uses(FilamentTestCase::class)->in('Filament');

/** @param  array<string, int>  $keep */
function rotation(array $keep, bool $enabled = true): void
{
    config(['backup-webdav.rotation' => ['enabled' => $enabled, 'daily' => 0, 'weekly' => 0, 'monthly' => 0, 'quarterly' => 0, 'yearly' => 0, ...$keep]]);
}

/** Put an archive on the server: two parts, the second one smaller. */
function remote(string $date, string $type = '', string $folder = '', array $parts = ['01' => 'full', '02' => 'end']): void
{
    $dir = rtrim(test()->workDir.'/dav/backups/app/'.$folder, '/');
    (new Filesystem)->ensureDirectoryExists($dir);
    foreach ($parts as $part => $content) {
        file_put_contents("{$dir}/my-app-{$type}{$date}-01-00-00.zip.part{$part}", $content);
    }
}

<?php

namespace Agroezinger\BackupWebdav\Tests;

use Agroezinger\BackupWebdav\BackupWebdavServiceProvider;
use Agroezinger\BackupWebdav\Runs\ProcessLock;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Support\Facades\DB;
use Orchestra\Testbench\TestCase as Orchestra;
use Spatie\Backup\BackupServiceProvider;
use Symfony\Component\Process\Process;

abstract class TestCase extends Orchestra
{
    public string $workDir;

    private ?Process $server = null;

    protected function setUp(): void
    {
        $this->workDir = sys_get_temp_dir().'/backup-webdav-'.bin2hex(random_bytes(4));
        foreach (['', '/source', '/dav', '/backups'] as $dir) {
            mkdir($this->workDir.$dir);
        }
        touch($this->workDir.'/db.sqlite');

        parent::setUp();

        // Laravel only wires CommandStarting/CommandFinished outside of unit tests
        $this->app->make(Kernel::class)->rerouteSymfonyCommandEvents();
        $this->app->make(Kernel::class)->setArtisan(null);
        $this->artisan('migrate')->run();
    }

    protected function tearDown(): void
    {
        $this->app?->make(ProcessLock::class)->release();
        $this->server?->stop(0);
        parent::tearDown();
        (new Filesystem)->deleteDirectory($this->workDir);
    }

    protected function getPackageProviders($app): array
    {
        return [BackupServiceProvider::class, BackupWebdavServiceProvider::class];
    }

    protected function defineEnvironment($app): void
    {
        $config = $app['config'];
        $config->set('app.key', 'base64:'.base64_encode(str_repeat('a', 32)));
        $config->set('cache.default', 'array');
        $config->set('mail.default', 'array');
        // A file, so that forked processes share the database
        $config->set('database.default', 'sqlite');
        $config->set('database.connections.sqlite', ['driver' => 'sqlite', 'database' => $this->workDir.'/db.sqlite', 'prefix' => '', 'busy_timeout' => 5000]);

        $config->set('filesystems.disks.backups', ['driver' => 'local', 'root' => $this->workDir.'/backups', 'throw' => true]);
        $config->set('backup.backup.name', 'My App');
        $config->set('backup.backup.source.files.include', [$this->workDir.'/source']);
        $config->set('backup.backup.source.files.exclude', []);
        $config->set('backup.backup.source.files.relative_path', $this->workDir.'/source');
        $config->set('backup.backup.source.databases', []);
        $config->set('backup.backup.destination.disks', ['backups']);
        $config->set('backup.backup.temporary_directory', $this->workDir.'/temp');
        // spatie's own mails off, so the tests only see ours
        $config->set('backup.notifications.notifications', array_fill_keys(
            array_map(fn (string $file) => 'Spatie\\Backup\\Notifications\\Notifications\\'.basename($file, '.php'), glob(dirname((new \ReflectionClass(BackupServiceProvider::class))->getFileName()).'/Notifications/Notifications/*.php')),
            [],
        ));

        $config->set('backup-webdav.lock_file', $this->workDir.'/lock');
        $config->set('backup-webdav.notify_mail', 'ops@example.test');
        $config->set('backup-webdav.webdav', [
            'url' => 'https://dav.example.test', 'username' => 'u', 'password' => 'p',
            'directory' => '/backups/app', 'chunk_mb' => 1, 'timeout' => 10, 'retries' => 2, 'retry_delay_ms' => 0,
        ]);
    }

    /** Start a real WebDAV server and point the config at it. */
    public function startWebdav(): void
    {
        $port = random_int(20000, 60000);
        $this->server = new Process([PHP_BINARY, '-d', 'post_max_size=0', '-S', "127.0.0.1:{$port}", __DIR__.'/Support/webdav-server.php'], null, ['DAV_ROOT' => $this->workDir.'/dav']);
        $this->server->start();
        for ($i = 0; $i < 100 && ! ($socket = @fsockopen('127.0.0.1', $port)); $i++) {
            usleep(50_000);
        }
        fclose($socket);

        config(['backup-webdav.webdav.url' => "http://127.0.0.1:{$port}"]);
    }

    /** Run $callback in a child process; returns the signal that killed it (0 = normal end). */
    public function inChildProcess(callable $callback): int
    {
        DB::disconnect();
        $pid = pcntl_fork();
        if ($pid === 0) {
            try {
                $callback();
            } finally {
                // no shutdown functions: PHPUnit must not report from the child
                posix_kill(getmypid(), SIGTERM);
            }
        }
        pcntl_waitpid($pid, $status);
        $signal = pcntl_wifsignaled($status) ? pcntl_wtermsig($status) : 0;

        return $signal === SIGTERM ? 0 : $signal;
    }

    /** @return list<string> names of the uploaded files in upload order */
    public function puts(): array
    {
        return is_file($this->workDir.'/dav/puts.log') ? file($this->workDir.'/dav/puts.log', FILE_IGNORE_NEW_LINES) : [];
    }
}

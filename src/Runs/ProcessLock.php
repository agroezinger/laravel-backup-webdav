<?php

namespace Agroezinger\BackupWebdav\Runs;

use RuntimeException;

/**
 * Only one process may create or upload a backup at a time. Uses flock(): the operating system releases the lock when
 * the process ends for whatever reason, even SIGKILL. So "a run is active but the lock is free" reliably means that
 * its process died – no guessing with timeouts.
 */
final class ProcessLock
{
    /** @var resource|null */
    private $handle = null;

    public function acquire(): bool
    {
        if ($this->handle !== null) {
            return false;
        }

        $path = (string) (config('backup-webdav.lock_file') ?: storage_path('framework/backup-webdav.lock'));
        // "e" = close on exec: a surviving child process (mysqldump) must not keep the lock
        $handle = @fopen($path, 'ce');
        if ($handle === false) {
            throw new RuntimeException("Backup lock file [{$path}] is not writable.");
        }

        if (! flock($handle, LOCK_EX | LOCK_NB)) {
            fclose($handle);

            return false;
        }

        $this->handle = $handle;

        return true;
    }

    public function release(): void
    {
        if ($this->handle !== null) {
            flock($this->handle, LOCK_UN);
            fclose($this->handle);
            $this->handle = null;
        }
    }

    public function isHeldHere(): bool
    {
        return $this->handle !== null;
    }

    /** Is any process (including this one) working on a backup? */
    public function isBusy(): bool
    {
        if ($this->isHeldHere() || ! $this->acquire()) {
            return true;
        }
        $this->release();

        return false;
    }
}

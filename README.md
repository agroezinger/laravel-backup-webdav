# Laravel Backup WebDAV

Off-site copies of your [spatie/laravel-backup](https://github.com/spatie/laravel-backup) archives on any WebDAV
server (Nextcloud, ownCloud, a NAS, a home server), plus a daily backup schedule that also works reliably on shared
hosting with a web cron.

- **Chunked upload**: archives are uploaded in parts (`name.zip.part01`, `.part02`, …) so no single request hits
  upload size or time limits. Plain HTTP (`PUT` / `MKCOL`), no WebDAV library needed.
- **Hands-off**: runs after every successful `backup:run`, deletes the local archive once uploaded (optional), keeps
  it and sends a mail when the upload fails.
- **Two schedule modes**: a plain `dailyAt()` for servers with a real cron or `schedule:work`, or a *catch-up* mode
  for shared hosting where a web cron calls `public/cron.php`. A missed call at exactly 02:00 no longer skips the
  whole day.
- **Extras for real-world hosting**: `mysqldump` for MariaDB (many hosts lack `mariadb-dump`), gate helper for
  [filament-spatie-laravel-backup](https://github.com/shuvroroy/filament-spatie-laravel-backup), and a
  `dailyWithCatchUp()` macro for your own daily commands.

## Requirements

- PHP 8.2+, Laravel 11, 12 or 13
- spatie/laravel-backup 9 or 10, configured with a backup disk (see below)

## Installation

```bash
composer require agroezinger/laravel-backup-webdav
php artisan vendor:publish --tag=backup-webdav-config   # optional
```

Configure spatie/laravel-backup as usual. Back up to a dedicated disk that is **not** part of the backed-up files,
e.g. in `config/filesystems.php`:

```php
'backups' => [
    'driver' => 'local',
    'root' => storage_path('app/backups'),
],
```

and in `config/backup.php`: `'destination' => ['disks' => ['backups']]`.

Then add the WebDAV target to your `.env`:

```dotenv
BACKUP_WEBDAV_URL=https://cloud.example.com/remote.php/dav/files/backup-user
BACKUP_WEBDAV_USERNAME=backup-user
BACKUP_WEBDAV_PASSWORD=app-password
BACKUP_WEBDAV_DIRECTORY=/backups/my-app
```

Without `BACKUP_WEBDAV_URL` nothing is uploaded and archives stay local.

## Scheduling

The package schedules `backup:run` itself (daily at `BACKUP_WEBDAV_SCHEDULE_AT`, default `02:00`). Remove your own
`backup:run` schedule entry, or set `BACKUP_WEBDAV_SCHEDULE=false` to keep scheduling it yourself.

### Regular server (default)

A system cron calls `php artisan schedule:run` every minute, or `php artisan schedule:work` runs under a process
manager (Supervisor, systemd, Forge daemon, …):

```dotenv
BACKUP_WEBDAV_SCHEDULE_MODE=scheduler
BACKUP_WEBDAV_SCHEDULE_AT=02:00
BACKUP_WEBDAV_TIMEZONE=Europe/Berlin   # optional, default: app.timezone
```

### Shared hosting with a web cron

Many shared hosts only offer a cron that calls a URL. Create the entry point once and commit it:

```bash
php artisan backup-webdav:install-cron --php=/usr/bin/php85
```

`public/cron.php` runs `artisan schedule:run` with the given CLI PHP binary, at most once every 50 seconds, and logs
every call to `storage/logs/cron.log`. Point the host's cron at `https://your-domain/cron.php` every minute and
switch to catch-up mode:

```dotenv
BACKUP_WEBDAV_SCHEDULE_MODE=url-cron
```

In this mode the backup is due from `02:00` until the end of the day and starts at most once a day. If the call at
02:00 is missed or late, the next call catches it up. The "started today" marker is stored in the default cache
store, so use a persistent one (`database`, `redis`, `file`).

### Catch-up for your own commands

```php
// routes/console.php
Schedule::command('reports:import')->dailyWithCatchUp('04:30', key: 'reports-import', timezone: 'Europe/Berlin');
```

Show the next run, e.g. in an admin page:

```php
use Agroezinger\BackupWebdav\Scheduling\DailyCatchUp;

$next = DailyCatchUp::make('reports-import', '04:30', 'Europe/Berlin')->nextRun(); // in the past = due now
$nextBackup = \Agroezinger\BackupWebdav\BackupWebdav::backupTask()->nextRun();
```

## Restoring

Download all parts of one backup and join them:

```bash
cat my-app-2026-12-07-02-00-00.zip.part* > my-app-2026-12-07-02-00-00.zip
```

## Filament

With [shuvroroy/filament-spatie-laravel-backup](https://github.com/shuvroroy/filament-spatie-laravel-backup) the
backup page checks the `create-backup`, `download-backup` and `delete-backup` gates. Define all three at once, e.g.
in `AppServiceProvider::boot()`:

```php
\Agroezinger\BackupWebdav\BackupWebdav::authorizeUsing(fn ($user) => $user->is_admin);
```

## Configuration reference

| Key (`config/backup-webdav.php`) | Env | Default |
|---|---|---|
| `webdav.url`, `.username`, `.password` | `BACKUP_WEBDAV_URL`, `_USERNAME`, `_PASSWORD` | – |
| `webdav.directory` | `BACKUP_WEBDAV_DIRECTORY` | `''` (root) |
| `webdav.chunk_mb` | `BACKUP_WEBDAV_CHUNK_MB` | `50` |
| `webdav.timeout` | `BACKUP_WEBDAV_TIMEOUT` | `600` s per request |
| `webdav.retries`, `.retry_delay_ms` | `BACKUP_WEBDAV_RETRIES`, `_RETRY_DELAY_MS` | `3`, `5000` |
| `delete_local_after_upload` | `BACKUP_WEBDAV_DELETE_LOCAL` | `true` |
| `notify_mail` | `BACKUP_WEBDAV_NOTIFY_MAIL` | `backup.notifications.mail.to` |
| `schedule.enabled` | `BACKUP_WEBDAV_SCHEDULE` | `true` |
| `schedule.mode` | `BACKUP_WEBDAV_SCHEDULE_MODE` | `scheduler` (`url-cron`) |
| `schedule.at` | `BACKUP_WEBDAV_SCHEDULE_AT` | `02:00` |
| `schedule.timezone` | `BACKUP_WEBDAV_TIMEZONE` | `app.timezone` |
| `mariadb_use_mysqldump` | `BACKUP_WEBDAV_MARIADB_USE_MYSQLDUMP` | `true` |

Retention is left to the WebDAV side (local archives are deleted after upload), so `backup:clean` is usually not
needed. Set `BACKUP_WEBDAV_DELETE_LOCAL=false` to keep local copies and run `backup:clean` yourself.

## Testing

```bash
composer install
composer test
```

## License

MIT – see [LICENSE.md](LICENSE.md).

# Laravel Backup WebDAV

Off-site copies of your [spatie/laravel-backup](https://github.com/spatie/laravel-backup) archives on any WebDAV
server (Nextcloud, ownCloud, a NAS, a home server), plus a daily backup schedule that also works reliably on shared
hosting with a web cron.

<picture>
  <source media="(prefers-color-scheme: dark)" srcset="art/backups-dark.png">
  <img src="art/backups-light.png" alt="Backup page with a running upload, its progress and the history">
</picture>

- **Chunked upload**: archives are uploaded in parts (`name.zip.part01`, `.part02`, …) so no single request hits
  upload size or time limits. Plain HTTP (`PUT` / `MKCOL`), no WebDAV library needed.
- **Resumable**: every uploaded part is recorded. After an error or a killed process the upload continues at the first
  missing part, and the local archive is deleted (optional) only after the parts were checked on the server.
- **Recorded**: every backup has a run with status, progress, duration, size and error, see [Runs](#runs).
- **Comments**: note why a backup was made ("before the update to 2.0"). The comment is shown in the history and
  travels with the archive as `README-BACKUP.txt`.
- **Rotation** (optional): keeps as many daily, weekly, monthly, quarterly and yearly backups on the WebDAV server as you
  want and deletes the rest, see [Rotation](#rotation-on-the-webdav-server).
- **No queue**: backups are run by the scheduler, so no queue worker timeout can kill them.
- **Two schedule modes**: a plain `dailyAt()` for servers with a real cron or `schedule:work`, or a *catch-up* mode
  for shared hosting where a web cron calls `public/cron.php`. A missed call at exactly 02:00 no longer skips the
  whole day.
- **Filament page** (optional): live status, history and all settings including the connection, in English and German,
  see [Filament page](#filament-page).
- **Extras for real-world hosting**: `mysqldump` for MariaDB (many hosts lack `mariadb-dump`) and a
  `dailyWithCatchUp()` macro for your own daily commands.

## Requirements

- PHP 8.2+, Laravel 11, 12 or 13
- spatie/laravel-backup 9 or 10, configured with a backup disk (see below)

## Installation

```bash
composer require agroezinger/laravel-backup-webdav
php artisan migrate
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

Then enter the WebDAV target on the [Filament page](#filament-page), or add it to your `.env`:

```dotenv
BACKUP_WEBDAV_URL=https://cloud.example.com/remote.php/dav/files/backup-user
BACKUP_WEBDAV_USERNAME=backup-user
BACKUP_WEBDAV_PASSWORD=app-password
BACKUP_WEBDAV_DIRECTORY=/backups/my-app
```

Without an address nothing is uploaded and archives stay local.

## Scheduling

The package requests a full backup itself (daily at `BACKUP_WEBDAV_SCHEDULE_AT`, default `02:00`). Remove your own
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
$nextBackup = \Agroezinger\BackupWebdav\BackupWebdav::nextRun(); // null without a schedule
```

## Rotation on the WebDAV server

Off by default, then nothing is ever deleted on the WebDAV server. Switch it on in the `.env` or on the Filament page:

```dotenv
BACKUP_WEBDAV_ROTATION=true
BACKUP_WEBDAV_KEEP_DAILY=7
BACKUP_WEBDAV_KEEP_WEEKLY=4
BACKUP_WEBDAV_KEEP_MONTHLY=6
BACKUP_WEBDAV_KEEP_QUARTERLY=4
BACKUP_WEBDAV_KEEP_YEARLY=2      # 0 = tier not used
```

Check first what would happen, this also works while the rotation is still off:

```bash
php artisan backup-webdav:rotate --dry-run
```

After every verified upload the archives are sorted into `daily/`, `weekly/`, `monthly/`, `quarterly/` and `yearly/`
below `BACKUP_WEBDAV_DIRECTORY`, each in a directory named after the date of the backup:

```text
daily/
    2026-12-15/
        my-app-2026-12-15-02-00-00.zip.part01
        my-app-2026-12-15-02-00-00.zip.part02
    2026-12-14/
weekly/
    2026-12-06/
monthly/
    2026-10-25/
```

The date is in the timezone of the schedule, while the file name uses the one of the app. Directories are created when
needed and removed when they are empty.

- **The tiers follow one another**: with the values above, the last 7 days are in `daily/`, then one backup for each of
  the 4 weeks before that in `weekly/`, then one for each of the 6 months before those, and so on. Several backups on
  one day count as one, the newest is kept. A month is represented by its last weekly backup, a quarter by its last
  monthly one.
- **Stored once**: an archive moves on (`MOVE`) when it gets older, it is never copied.
- **Outages are harmless**: only days, weeks, … with a backup are counted. Nothing expires while no new backups arrive.
- **Full, database and files backups** are counted separately.
- **Existing archives** in the upload directory are sorted in as well. Files that do not carry the name of a backup of
  this app are never touched. Incomplete archives are left alone, except for the remains of an upload that was given up
  and can no longer continue.
- **Failure**: you get a mail, the backup itself is not affected, and the next upload tries again. If any directory cannot
  be listed, nothing is changed.

### Backups that must not be deleted

Several backups on one day count as one, so the nightly backup replaces the one you made before an update. Protect it, for
a number of days or forever: in the start dialog of the page, later with "Protection" in the history or the list of WebDAV
backups, or in code:

```php
use Agroezinger\BackupWebdav\Rotation\Protection;

BackupWebdav::request(comment: 'Before the update to 2.0', protection: Protection::days(30));   // or Protection::forever()
$run->protect(Protection::forever());   // later; null = back into the normal rotation
```

```bash
php artisan backup-webdav:request --comment="Before the update" --keep=30     # or --keep=forever
```

- **Not part of the rotation**: a protected backup does not count for any tier, the regular backups are kept as if it did
  not exist. It is moved to `protected/2026-12-31_forever/` or `protected/2026-12-31_until-2027-01-30/` by the next
  rotation; the protection applies at once.
- **After the last day** it is deleted, but only when there is a newer regular backup of the same type.
- **Protection removed**: it takes part in the rotation again, like any other backup of its day.
- **Without the history**: the directory name counts, so the protection survives a restored database. An archive that you
  move into `protected/` yourself is kept forever. What was set on the page wins over the directory.
- **Local archives**: protected ones do not count for `keep_local` and are not deleted by it. After an upload the local
  copy is still deleted (`delete_local_after_upload`).

The WebDAV user needs permission to list, move and delete. Switch off any other clean-up job for this directory, and give
each app its own one.

## Runs

`backup-webdav:process` is scheduled every minute and starts only when there is something to do. It runs requested
backups, continues interrupted uploads and reports backups whose process died.

```php
use Agroezinger\BackupWebdav\BackupWebdav;
use Agroezinger\BackupWebdav\Enums\BackupType;
use Agroezinger\BackupWebdav\Models\BackupRun;
use Agroezinger\BackupWebdav\Runs\BackupProgress;

BackupWebdav::request(BackupType::Full, by: $user->name);   // e.g. from a button, starts within a minute
BackupWebdav::request(BackupType::Full, comment: 'Before the update to 2.0');   // optional, see below

$run = BackupRun::latest('id')->first();
$run->status;                                // requested, dumping, zipping, uploading, completed, failed, aborted, …
BackupProgress::of($run)->percent;           // exact for uploads, estimated for the zip
```

- **Only one at a time**: a file lock (`flock`) keeps two backups from deleting each other's temporary files. A direct
  `backup:run` is refused while another backup is running. The lock file must be on a local disk.
- **Killed process**: the operating system frees the lock, so the next minute notices. An upload continues; an
  unfinished archive is marked as aborted and mailed, but not restarted.
- **Hosts that kill long processes**: set `BACKUP_WEBDAV_PROCESS_MAX_MINUTES` a bit below their limit. Archive and
  upload then run in separate processes and the upload is spread over as many as it needs. Creating the archive cannot
  be split; if it takes too long, exclude files. One part must fit into the limit too, see `BACKUP_WEBDAV_CHUNK_MB`.
- **Failed upload**: tried again after 1, 5, 15 and 60 minutes, then mailed. `RunUploader::retry($run)` starts over.
- **Comment**: optional, at most 255 characters, from the start dialog of the page,
  `backup-webdav:request --comment="…"` or `request(comment: …)`. It is shown in the history, the details and the list
  of WebDAV backups, and written into the zip as `README-BACKUP.txt` (application, contents, time, started by, comment),
  so it stays with the archive even when the history is gone. Encrypted archives encrypt it like every other file.
  Backups without a comment get no such file.
- **Direct `backup:run`** (SSH, your own schedule) is recorded too and uploads right away in the same process.
- **Stale alert**: a daily mail when the last complete backup is too old. It needs the cron itself, so it cannot tell
  you that the cron is down.

### Changing settings at runtime

`Runs\Settings` stores the connection (`webdav_url`, `webdav_username`, `webdav_password`, `webdav_directory`,
`webdav_chunk_mb`), the schedule (`schedule_enabled`, `schedule_at`, `process_max_minutes`), the rotation
(`rotation_enabled`, `rotation_daily` … `rotation_yearly`), `notify_mail`, `upload_enabled`, `delete_local_after_upload`,
`keep_local`, `stale_alert_enabled` and `stale_alert_hours` in the database. A stored value wins over the config and the
`.env`, so with the Filament page no `BACKUP_WEBDAV_…` entry is needed.

The password is stored encrypted with the `APP_KEY` and only works in the `APP_ENV` it was saved in. A production
database copied to another machine therefore never touches the production backups. The page never shows it, and asks
for it again when the address or the user name changes.

## Restoring

Download all parts of one backup and join them:

```bash
cat my-app-2026-12-07-02-00-00.zip.part* > my-app-2026-12-07-02-00-00.zip
```

With the rotation, look in `daily/<date>/`, `weekly/<date>/`, …; the backup page shows the directory in the details.

## Filament page

Optional, for Filament 5. Shows what a backup is doing right now (database, zip, upload with progress), the history and
the backups that are on the WebDAV server, and lets you start backups, retry uploads, download or delete local archives and change the settings. It needs nothing
but Filament, and replaces
[filament-spatie-laravel-backup](https://github.com/shuvroroy/filament-spatie-laravel-backup), unless you want to
[keep that](#keeping-filament-spatie-laravel-backup).

```php
use Agroezinger\BackupWebdav\Filament\BackupWebdavPlugin;

$panel->plugin(
    BackupWebdavPlugin::make()
        ->navigationGroup('System')   // all optional: navigationSort(), navigationIcon(), navigationLabel(), usingPage(), settingsOnly()
);
```

The page is hidden until you define who may use it, e.g. in `AppServiceProvider::boot()`:

```php
\Agroezinger\BackupWebdav\BackupWebdav::authorizeUsing(fn ($user) => $user->is_admin);
```

This defines the `create-backup`, `download-backup` and `delete-backup` gates; define them one by one for finer
control. The settings need both `create-backup` and `delete-backup`. No Tailwind `@source` entry is needed. Texts are
available in English and German (`php artisan vendor:publish --tag=backup-webdav-translations`).

Each button opens a small dialog with an optional comment, e.g. "Full backup before the update to 2.0". Buttons only
request a backup; `backup-webdav:process` starts it within a minute. If nothing happens for three
minutes, the page points out that the cron is probably not running.

### Settings

Connection, schedule, retention and mails can be changed on the page (gear icon), so nothing has to be added to the
`.env`. **Test connection** creates, uploads, lists, moves and deletes a tiny file with the values in the form and thus
checks every permission that the upload and the rotation need.

<picture>
  <source media="(prefers-color-scheme: dark)" srcset="art/settings-dark.png">
  <img src="art/settings-light.png" alt="Settings with the cards WebDAV server, mails, retention and schedule">
</picture>

### Keeping filament-spatie-laravel-backup

You can stay with [shuvroroy/filament-spatie-laravel-backup](https://github.com/shuvroroy/filament-spatie-laravel-backup)
and use this package only for schedule, upload, rotation and alerts:

- Register `BackupWebdavPlugin::make()->settingsOnly()`. It adds a page with the settings above instead of a second
  backup page. Or leave the plugin out and configure everything in the `.env`.
- `BackupWebdav::authorizeUsing()` defines the gates that plugin asks for as well.
- It lists local archives only. To see any, set `BACKUP_WEBDAV_DELETE_LOCAL=false` and limit them with
  `BACKUP_WEBDAV_KEEP_LOCAL`.
- Its buttons run the backup in a queue job, and the upload follows in the same job. Give both enough time with
  `->timeout()` on that plugin and a higher `retry_after` of the queue connection. Scheduled backups do not use the queue.

<picture>
  <source media="(prefers-color-scheme: dark)" srcset="art/settings-only-dark.png">
  <img src="art/settings-only-light.png" alt="Settings page next to the backup page of filament-spatie-laravel-backup">
</picture>

## Configuration reference

| Key (`config/backup-webdav.php`) | Env | Default |
|---|---|---|
| `webdav.url`, `.username`, `.password` | `BACKUP_WEBDAV_URL`, `_USERNAME`, `_PASSWORD` | – |
| `webdav.directory` | `BACKUP_WEBDAV_DIRECTORY` | `''` (root) |
| `webdav.chunk_mb` | `BACKUP_WEBDAV_CHUNK_MB` | `50` |
| `webdav.timeout` | `BACKUP_WEBDAV_TIMEOUT` | `600` s per request |
| `webdav.retries`, `.retry_delay_ms` | `BACKUP_WEBDAV_RETRIES`, `_RETRY_DELAY_MS` | `3`, `5000` |
| `upload_enabled` | `BACKUP_WEBDAV_UPLOAD` | `true` |
| `upload_retry_minutes` | – | `[1, 5, 15, 60]` |
| `keep_local` | `BACKUP_WEBDAV_KEEP_LOCAL` | `null` (all) |
| `rotation.enabled` | `BACKUP_WEBDAV_ROTATION` | `false` |
| `rotation.daily`, `.weekly`, `.monthly`, `.quarterly`, `.yearly` | `BACKUP_WEBDAV_KEEP_DAILY`, `_WEEKLY`, `_MONTHLY`, `_QUARTERLY`, `_YEARLY` | `7`, `4`, `6`, `4`, `2` |
| `history_days` | `BACKUP_WEBDAV_HISTORY_DAYS` | `90` |
| `stale_alert.enabled`, `.hours` | `BACKUP_WEBDAV_STALE_ALERT`, `_STALE_ALERT_HOURS` | `true`, `26` |
| `process.enabled`, `.background` | `BACKUP_WEBDAV_PROCESS`, `_PROCESS_BACKGROUND` | `true`, `true` |
| `process.max_minutes` | `BACKUP_WEBDAV_PROCESS_MAX_MINUTES` | `null` (no limit) |
| `lock_file` | `BACKUP_WEBDAV_LOCK_FILE` | `storage/framework/backup-webdav.lock` |
| `delete_local_after_upload` | `BACKUP_WEBDAV_DELETE_LOCAL` | `true` |
| `notify_mail` | `BACKUP_WEBDAV_NOTIFY_MAIL` | `backup.notifications.mail.to` |
| `schedule.enabled` | `BACKUP_WEBDAV_SCHEDULE` | `true` |
| `schedule.mode` | `BACKUP_WEBDAV_SCHEDULE_MODE` | `scheduler` (`url-cron`) |
| `schedule.at` | `BACKUP_WEBDAV_SCHEDULE_AT` | `02:00` |
| `schedule.timezone` | `BACKUP_WEBDAV_TIMEZONE` | `app.timezone` |
| `mariadb_use_mysqldump` | `BACKUP_WEBDAV_MARIADB_USE_MYSQLDUMP` | `true` |

Local archives are deleted after the upload and the [rotation](#rotation-on-the-webdav-server) takes care of the WebDAV
server, so `backup:clean` is usually not needed. To keep local copies, set `BACKUP_WEBDAV_DELETE_LOCAL=false` and limit them with `BACKUP_WEBDAV_KEEP_LOCAL`.

## Upgrading

See [CHANGELOG.md](CHANGELOG.md), it lists the steps from 1.x to 2.0. From 2.1 to 2.2, run `php artisan migrate`.

## Testing

```bash
composer install
composer test
```

## License

MIT – see [LICENSE.md](LICENSE.md).

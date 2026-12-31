# Changelog

All notable changes to this package. Versions follow [Semantic Versioning](https://semver.org).

## 2.3.0 – 2026-12-31

### Added

- **Protected backups**: a backup can be kept forever or for a number of days, chosen when starting it, later in the
  history or the list of WebDAV backups, with `backup-webdav:request --keep=30` (or `--keep=forever`), or with
  `BackupWebdav::request(protection: Protection::days(30))`. It is stored in `protected/` and does not count for the
  rotation or `keep_local`. Run `php artisan migrate` (new column `protection`).

## 2.2.0 – 2026-12-21

### Added

- **Comment per backup**: the buttons of the Filament page open a dialog with an optional comment, also
  `backup-webdav:request --comment="…"` and `BackupWebdav::request(comment: …)`. It is shown in the history, the
  details, the running backup and the list of WebDAV backups, and written into the zip as `README-BACKUP.txt`.
  Run `php artisan migrate` (new column `comment`).

## 2.1.1 – 2026-12-15

### Fixed

- **Apps with immutable dates** (`Date::use(CarbonImmutable::class)`): the backup page answered with an error 500 as soon
  as there was a completed backup, and the hourly check for backups that are too old failed. Affects 2.0.0 and 2.1.0.

## 2.1.0 – 2026-12-15

### Added

- **Filament page**: lists the backups that are really on the WebDAV server, by directory, with date, size and parts.

### Changed

- **Rotation**: every backup gets a directory of its own, named after its date: `daily/2026-12-15/`, `monthly/2026-10-25/`.
  Archives sorted by 2.0 directly into `daily/`, `weekly/`, … are moved by the next rotation. Directories that become
  empty are removed, others are left alone.
- **Rotation**: days, weeks, … are counted in the timezone of the schedule instead of the app timezone.

## 2.0.0 – 2026-12-15

### Upgrading from 1.x

1. Run `php artisan migrate`. Uploads now need the tables of this package; without them nothing is uploaded.
2. Make sure the scheduler runs **every minute** (`schedule:run` by cron, `schedule:work`, or the web cron with
   `public/cron.php`). `backup-webdav:process` does the work now, also for the daily backup.
3. If your `config/backup-webdav.php` is published, compare it with the new one. Missing top-level keys use the defaults.
4. If you referenced `Listeners\UploadBackupToWebdav`, remove that. Use `BackupWebdav::request()` to start a backup.

Existing archives on the WebDAV server stay as they are. The rotation is off until you switch it on.

### Added

- **Rotation on the WebDAV server**: keeps a number of daily, weekly, monthly, quarterly and yearly backups in directories
  of their own and deletes expired ones. `backup-webdav:rotate --dry-run` shows what would happen.
- **Filament page** (optional, Filament 5) with live status, history, retry, download and settings. Needs nothing but
  Filament.
- **Settings in the database**: connection, schedule, retention and mails can be changed on the page instead of in the
  `.env`, including a connection test. The password is stored encrypted and only works in the `APP_ENV` it was saved in.
- `BackupWebdavPlugin::settingsOnly()` adds just the settings page, to keep
  [filament-spatie-laravel-backup](https://github.com/shuvroroy/filament-spatie-laravel-backup) as the backup page.
- **Runs**: every backup is recorded with status, progress, duration, size and error (`Models\BackupRun`).
- **Resumable uploads**: after an error or a killed process the upload continues at the first missing part, with new
  attempts after 1, 5, 15 and 60 minutes.
- `BACKUP_WEBDAV_PROCESS_MAX_MINUTES` spreads the work over several processes for hosts that kill long ones.
- `BACKUP_WEBDAV_KEEP_LOCAL` limits the number of local archives, `BACKUP_WEBDAV_UPLOAD=false` switches uploads off.
- A mail when the last complete backup is too old, on by default (`BACKUP_WEBDAV_STALE_ALERT`).

### Changed

- The local archive is deleted only after the size of every part was checked on the server.
- Only one backup runs at a time; a second `backup:run` is refused.
- A failed upload sends a mail after the last attempt, not after the first error.
- Database-only and files-only archives carry their type in the name on the WebDAV server.
- WebDAV requests answered with a client error such as "not found" are no longer repeated.

### Removed

- `Listeners\UploadBackupToWebdav`

## 1.0.1

- Added a security policy.

## 1.0.0

- Initial release: chunked WebDAV upload for spatie/laravel-backup and a daily schedule with catch-up for web crons.

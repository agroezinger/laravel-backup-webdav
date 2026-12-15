<?php

return [

    /*
    |--------------------------------------------------------------------------
    | WebDAV target
    |--------------------------------------------------------------------------
    |
    | After every successful `backup:run`, the newest archive is uploaded here in
    | parts of `chunk_mb` (name.zip.part01, .part02, …) so no single request hits
    | upload size or time limits. Reassemble with: cat name.zip.part* > name.zip
    | Leave the URL empty to disable the upload (archives then stay local).
    | Values saved on the Filament page win over the ones in this file.
    |
    */

    'webdav' => [
        'url' => env('BACKUP_WEBDAV_URL'),
        'username' => env('BACKUP_WEBDAV_USERNAME'),
        'password' => env('BACKUP_WEBDAV_PASSWORD'),
        'directory' => env('BACKUP_WEBDAV_DIRECTORY', ''),
        'chunk_mb' => (int) env('BACKUP_WEBDAV_CHUNK_MB', 50),
        'timeout' => (int) env('BACKUP_WEBDAV_TIMEOUT', 600),
        // Each request is retried on failure (e.g. a flaky home connection).
        'retries' => (int) env('BACKUP_WEBDAV_RETRIES', 3),
        'retry_delay_ms' => (int) env('BACKUP_WEBDAV_RETRY_DELAY_MS', 5000),
    ],

    // Upload at all? Off (or no URL above) = backups stay local.
    'upload_enabled' => (bool) env('BACKUP_WEBDAV_UPLOAD', true),

    // Minutes to wait after the 1st, 2nd, … failed attempt. An upload resumes at the first missing part; the counter
    // starts over with every uploaded part. After the last delay the upload counts as failed and a mail is sent.
    'upload_retry_minutes' => [1, 5, 15, 60],

    // Delete the local archive once it is uploaded (see `rotation` for the copies on the WebDAV server).
    // On upload failure the archive is kept locally, see keep_local.
    'delete_local_after_upload' => (bool) env('BACKUP_WEBDAV_DELETE_LOCAL', true),

    // How many archives may stay on the server (not uploaded, or delete_local_after_upload is off).
    // Older ones are deleted after the next backup. null = keep all. Only archives listed in the history are touched.
    'keep_local' => env('BACKUP_WEBDAV_KEEP_LOCAL'),

    /*
    |--------------------------------------------------------------------------
    | Rotation on the WebDAV server
    |--------------------------------------------------------------------------
    |
    | After every upload the archives are sorted into daily/, weekly/, monthly/,
    | quarterly/ and yearly/ below webdav.directory, each in a directory named
    | after its date (daily/2026-12-15/), and expired ones are deleted.
    | The tiers follow one another: 7 daily + 4 weekly = the last 7 days, then one
    | backup for each of the 4 weeks before. 0 = tier not used. Full, database and
    | files backups are counted separately. The WebDAV user needs permission to
    | list, move and delete. Off = nothing is ever deleted on the WebDAV server.
    |
    */

    'rotation' => [
        'enabled' => (bool) env('BACKUP_WEBDAV_ROTATION', false),
        'daily' => (int) env('BACKUP_WEBDAV_KEEP_DAILY', 7),
        'weekly' => (int) env('BACKUP_WEBDAV_KEEP_WEEKLY', 4),
        'monthly' => (int) env('BACKUP_WEBDAV_KEEP_MONTHLY', 6),
        'quarterly' => (int) env('BACKUP_WEBDAV_KEEP_QUARTERLY', 4),
        'yearly' => (int) env('BACKUP_WEBDAV_KEEP_YEARLY', 2),
    ],

    // Days a finished run stays in the history (kept longer while its archive is still stored locally).
    'history_days' => (int) env('BACKUP_WEBDAV_HISTORY_DAYS', 90),

    // Mail, at most once a day, when the last complete backup (uploaded, if uploads are on) is older than this.
    'stale_alert' => [
        'enabled' => (bool) env('BACKUP_WEBDAV_STALE_ALERT', true),
        'hours' => (int) env('BACKUP_WEBDAV_STALE_ALERT_HOURS', 26),
    ],

    // Recipient of all mails of this package; null falls back to backup.notifications.mail.to.
    'notify_mail' => env('BACKUP_WEBDAV_NOTIFY_MAIL'),

    /*
    |--------------------------------------------------------------------------
    | Schedule
    |--------------------------------------------------------------------------
    |
    | The package requests a full backup once a day at `at` (in `timezone`, null =
    | app.timezone); `backup-webdav:process` (see below) then runs it. `mode`:
    |
    | - "scheduler": a plain dailyAt() – for servers with a real cron calling
    |   `schedule:run` every minute, or `schedule:work` under a process manager.
    | - "url-cron":  for shared hosting where a web cron calls public/cron.php
    |   (see `php artisan backup-webdav:install-cron`). Due from `at` until the end
    |   of the day and started at most once a day, so a missed call at exactly
    |   that minute is caught up on the next one.
    |
    */

    'schedule' => [
        'enabled' => (bool) env('BACKUP_WEBDAV_SCHEDULE', true),
        'mode' => env('BACKUP_WEBDAV_SCHEDULE_MODE', 'scheduler'),
        'at' => env('BACKUP_WEBDAV_SCHEDULE_AT', '02:00'),
        'timezone' => env('BACKUP_WEBDAV_TIMEZONE'),
    ],

    /*
    |--------------------------------------------------------------------------
    | Processing
    |--------------------------------------------------------------------------
    |
    | `backup-webdav:process` is scheduled every minute. It runs requested backups
    | (button or schedule), resumes interrupted uploads and reports runs whose
    | process died. No queue involved, so no worker timeout applies. It starts only
    | when there is something to do.
    |
    | `background` => false if the host kills background processes when the cron
    | call ends; later tasks of the same minute then wait for the backup.
    |
    */

    'process' => [
        'enabled' => (bool) env('BACKUP_WEBDAV_PROCESS', true),
        'background' => (bool) env('BACKUP_WEBDAV_PROCESS_BACKGROUND', true),
        // For hosts that kill long processes: set it a bit below their limit. Archive and upload then run in separate
        // processes, and an upload stops in time and continues in the next one. Creating the archive itself cannot be
        // split, it must fit into the limit. null = no limit
        'max_minutes' => env('BACKUP_WEBDAV_PROCESS_MAX_MINUTES'),
    ],

    // Must be on a local disk that supports flock(). null = storage/framework/backup-webdav.lock
    'lock_file' => env('BACKUP_WEBDAV_LOCK_FILE'),

    // spatie/laravel-backup dumps MariaDB with `mariadb-dump`. Many hosts (and the
    // Laravel Sail image) only ship `mysqldump`, MariaDB's compatible client.
    'mariadb_use_mysqldump' => (bool) env('BACKUP_WEBDAV_MARIADB_USE_MYSQLDUMP', true),

];

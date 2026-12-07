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

    // Delete the local archive once it is uploaded (retention is left to the WebDAV side).
    // On upload failure the archive is always kept locally.
    'delete_local_after_upload' => (bool) env('BACKUP_WEBDAV_DELETE_LOCAL', true),

    // Recipient of the "upload failed" mail; null falls back to backup.notifications.mail.to.
    'notify_mail' => env('BACKUP_WEBDAV_NOTIFY_MAIL'),

    /*
    |--------------------------------------------------------------------------
    | Schedule
    |--------------------------------------------------------------------------
    |
    | The package schedules `backup:run` once a day at `at` (in `timezone`, null =
    | app.timezone). `mode` decides how:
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

    // spatie/laravel-backup dumps MariaDB with `mariadb-dump`. Many hosts (and the
    // Laravel Sail image) only ship `mysqldump`, MariaDB's compatible client.
    'mariadb_use_mysqldump' => (bool) env('BACKUP_WEBDAV_MARIADB_USE_MYSQLDUMP', true),

];

<?php

return [
    'upload_failed' => [
        'subject' => ':app backup: upload to WebDAV failed',
        'body' => "The backup :path was created locally but could not be uploaded to the WebDAV server, even after several attempts:\n\n:error",
    ],
    'backup_failed' => [
        'subject' => ':app backup: failed',
        'body' => "The backup could not be created:\n\n:error",
    ],
    'aborted' => [
        'subject' => ':app backup: aborted',
        'body' => "The backup of :started ended unexpectedly (step: :phase). It is not restarted automatically.\n\nPossible reasons: the server killed the process (run time, memory) or was restarted.",
    ],
    'stale' => [
        'subject' => ':app backup: no recent backup',
        'body' => "No complete backup has arrived for more than :hours hours.\n\nLast complete backup: :last",
    ],
    'rotation_failed' => [
        'subject' => ':app backup: rotation on the WebDAV server failed',
        'body' => "The backup was uploaded, but sorting and deleting old backups on the WebDAV server failed. It is tried again after the next upload.\n\n:error",
    ],
    'never' => 'none yet',
    'already_running' => 'A backup is already running.',
    'process_died' => 'The process ended unexpectedly.',
    'upload_interrupted' => 'The upload was interrupted.',
    'phases' => [
        'preparing' => 'preparation',
        'dumping' => 'database dump',
        'zipping' => 'creating the zip',
        'storing' => 'storing the zip',
    ],
    'readme' => [
        'app' => 'Application',
        'type' => 'Contents',
        'created' => 'Created',
        'by' => 'Started by',
        'comment' => 'Comment',
    ],
];

<?php

return [
    'upload_failed' => [
        'subject' => ':app backup: upload to WebDAV failed',
        'body' => "The backup :path was created locally but could not be uploaded to the WebDAV server:\n\n:error",
    ],
];

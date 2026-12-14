<?php

namespace Agroezinger\BackupWebdav\Runs;

use Illuminate\Support\Facades\Mail;
use Throwable;

final class Notifier
{
    /** @param  array<string, string|int>  $replace */
    public function send(string $message, array $replace = []): void
    {
        $to = config('backup-webdav.notify_mail') ?: config('backup.notifications.mail.to');
        if (blank($to)) {
            return;
        }

        $replace['app'] = config('app.name');

        try {
            Mail::raw(
                __("backup-webdav::messages.{$message}.body", $replace),
                fn ($mail) => $mail->to($to)->subject(__("backup-webdav::messages.{$message}.subject", $replace)),
            );
        } catch (Throwable $e) {
            report($e); // a broken mail server must not stop the backup
        }
    }
}

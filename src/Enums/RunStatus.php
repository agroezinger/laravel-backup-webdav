<?php

namespace Agroezinger\BackupWebdav\Enums;

enum RunStatus: string
{
    case Requested = 'requested';
    case Preparing = 'preparing';
    case Dumping = 'dumping';
    case Zipping = 'zipping';
    case Storing = 'storing';
    case UploadPending = 'upload_pending';
    case Uploading = 'uploading';
    case Completed = 'completed';
    case Failed = 'failed';
    case Aborted = 'aborted';

    /** @return list<self> a process is creating the archive – it cannot be resumed if that process dies */
    public static function creating(): array
    {
        return [self::Preparing, self::Dumping, self::Zipping, self::Storing];
    }

    public function isCreating(): bool
    {
        return in_array($this, self::creating(), true);
    }

    public function isFinished(): bool
    {
        return in_array($this, [self::Completed, self::Failed, self::Aborted], true);
    }
}

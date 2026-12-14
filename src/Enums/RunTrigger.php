<?php

namespace Agroezinger\BackupWebdav\Enums;

enum RunTrigger: string
{
    case Manual = 'manual';
    case Schedule = 'schedule';
    /** `backup:run` called directly, e.g. via SSH or by the app's own schedule. */
    case Console = 'console';
}

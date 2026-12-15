<?php

namespace Agroezinger\BackupWebdav\Enums;

use Carbon\CarbonInterface;

/** One directory per tier on the WebDAV server, from the most recent backups to the oldest. */
enum RotationTier: string
{
    case Daily = 'daily';
    case Weekly = 'weekly';
    case Monthly = 'monthly';
    case Quarterly = 'quarterly';
    case Yearly = 'yearly';

    /** Backups with the same key belong to the same day, week, … – one of them is kept. */
    public function period(CarbonInterface $date): string
    {
        return match ($this) {
            self::Daily => $date->format('Y-m-d'),
            self::Weekly => $date->format('o-W'),
            self::Monthly => $date->format('Y-m'),
            self::Quarterly => $date->format('Y').'-Q'.$date->quarter,
            self::Yearly => $date->format('Y'),
        };
    }
}

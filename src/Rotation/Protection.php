<?php

namespace Agroezinger\BackupWebdav\Rotation;

use Agroezinger\BackupWebdav\BackupWebdav;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use InvalidArgumentException;

/**
 * Keeps a backup out of the rotation, forever or up to and including a day.
 *
 * On the WebDAV server it is part of the directory name (protected/2026-12-31_forever/), so it survives without the
 * history, e.g. after the database was restored from that very backup.
 */
final readonly class Protection
{
    public const DIRECTORY = 'protected';

    /** Stored for a run whose protection was removed, until the rotation has moved the archive. */
    public const REMOVED = 'none';

    public const MAX_DAYS = 3650;

    private function __construct(
        /** Y-m-d in the timezone of the schedule; null = forever */
        public ?string $until,
    ) {}

    public static function forever(): self
    {
        return new self(null);
    }

    /** Counted from today. */
    public static function days(int $days): self
    {
        if ($days < 1 || $days > self::MAX_DAYS) {
            throw new InvalidArgumentException('The number of days must be between 1 and '.self::MAX_DAYS.'.');
        }

        return new self(self::today()->addDays($days)->format('Y-m-d'));
    }

    /** From the column of a run; null = none. */
    public static function parse(?string $value): ?self
    {
        return match (true) {
            $value === 'forever' => self::forever(),
            $value !== null && preg_match('~^\d{4}-\d\d-\d\d$~', $value) === 1 => new self($value),
            default => null,
        };
    }

    /** From the directories an archive is in. Several = a move was interrupted, the longest protection counts. */
    public static function fromFolders(array $folders): ?self
    {
        $found = null;
        foreach ($folders as $folder) {
            [$root, $name] = [...explode('/', (string) $folder, 2), ''];
            if ($root !== self::DIRECTORY) {
                continue;
            }

            // Anything put there by hand without an end is protected forever
            $protection = preg_match('~_until-(\d{4}-\d\d-\d\d)$~', $name, $match) ? new self($match[1]) : self::forever();
            if ($found === null || $protection->until === null || ($found->until !== null && $protection->until > $found->until)) {
                $found = $protection;
            }
        }

        return $found;
    }

    public function isExpired(): bool
    {
        return $this->until !== null && self::today()->format('Y-m-d') > $this->until;
    }

    public function folder(CarbonInterface $date): string
    {
        return self::DIRECTORY.'/'.$date->format('Y-m-d').($this->until === null ? '_forever' : '_until-'.$this->until);
    }

    public function value(): string
    {
        return $this->until ?? 'forever';
    }

    private static function today(): CarbonImmutable
    {
        return CarbonImmutable::now(BackupWebdav::backupTask()->timezone());
    }
}

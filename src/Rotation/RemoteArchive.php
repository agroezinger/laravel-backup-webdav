<?php

namespace Agroezinger\BackupWebdav\Rotation;

use Agroezinger\BackupWebdav\BackupWebdav;
use Agroezinger\BackupWebdav\Enums\BackupType;
use Agroezinger\BackupWebdav\Models\BackupRun;
use Carbon\CarbonImmutable;
use Illuminate\Support\Str;

/** One backup of this app on the WebDAV server, possibly spread over two directories by an interrupted move. */
final class RemoteArchive
{
    /** @var array<int, array<string, int|null>> part => directory ('' = upload directory) => bytes, null = unknown */
    public array $parts = [];

    private function __construct(
        public readonly string $name,
        public readonly BackupType $type,
        public readonly CarbonImmutable $date,
    ) {}

    /** @return array{0: self, 1: int}|null archive and part number, null = not a file of this app */
    public static function parse(string $file): ?array
    {
        $app = preg_quote(Str::slug((string) config('backup.backup.name')), '~');
        $prefix = preg_quote((string) config('backup.backup.destination.filename_prefix'), '~');

        // The type is in front of the prefix for `backup:run --only-db`, see RunRecorder::remoteName()
        if (! preg_match("~^({$app}-(?:(database|files)-)?{$prefix}(?:(database|files)-)?(\d{4}-\d\d-\d\d-\d\d-\d\d-\d\d)\.zip)\.part(\d{2,})$~", $file, $match)) {
            return null;
        }

        $date = CarbonImmutable::createFromFormat('!Y-m-d-H-i-s', $match[4]);
        if (! $date || $date->format('Y-m-d-H-i-s') !== $match[4]) {
            return null;
        }

        // File names are in the app timezone. Use the one of the schedule: 01:30 in Berlin is still the day before in UTC
        $date = $date->setTimezone(BackupWebdav::backupTask()->timezone());

        $type = BackupType::tryFrom($match[2] ?: $match[3]) ?? BackupType::Full;

        return [new self($match[1], $type, $date), (int) $match[5]];
    }

    /** Only complete archives get into a tier directory, so there a missing part has another reason. */
    public function isSorted(): bool
    {
        foreach ($this->parts as $copies) {
            if (array_diff(array_keys($copies), ['']) !== []) {
                return true;
            }
        }

        return false;
    }

    /** Deleting starts with part 1. */
    public function isPartlyDeleted(): bool
    {
        return $this->isSorted() && ! isset($this->parts[1]);
    }

    public function isComplete(?BackupRun $run): bool
    {
        $count = count($this->parts);
        for ($part = 1; $part <= $count; $part++) {
            if (! isset($this->parts[$part])) {
                return false;
            }
        }

        if ($run !== null) {
            return $run->uploaded_at !== null && ($run->parts_total === null || $run->parts_total === $count);
        }

        return $this->isSorted() || $this->endsWithSmallerPart();
    }

    /** Null = the server does not report sizes. */
    public function bytes(): ?int
    {
        $sizes = array_map(fn (array $copies) => max($copies), $this->parts);

        return in_array(null, $sizes, true) ? null : array_sum($sizes);
    }

    /** @return list<string> directories that hold parts of it */
    public function directories(): array
    {
        return array_values(array_unique(array_merge(...array_map('array_keys', array_values($this->parts)))));
    }

    /**
     * For uploads that are not in the history (anymore): an unfinished one consists of full parts only. Full parts are
     * whole megabytes, an archive practically never is.
     */
    private function endsWithSmallerPart(): bool
    {
        $count = count($this->parts);
        $last = max($this->parts[$count]);
        if ($last === null) {
            return false;
        }

        return $count === 1 ? $last % (1024 * 1024) !== 0 : $last < max($this->parts[1]);
    }
}

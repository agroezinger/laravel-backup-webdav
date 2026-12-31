<?php

namespace Agroezinger\BackupWebdav\Rotation;

use Agroezinger\BackupWebdav\Enums\RotationTier;

/** What happens to one archive. */
final readonly class RotationStep
{
    public function __construct(
        public RemoteArchive $archive,
        /** null = delete, unless protected */
        public ?RotationTier $tier,
        /** Not complete: left alone, nothing is moved or deleted. */
        public bool $skipped = false,
        /** Not part of the rotation. */
        public ?Protection $protection = null,
    ) {}

    public function action(): string
    {
        return match (true) {
            $this->skipped => 'skip',
            $this->folder() === null => 'delete',
            $this->archive->directories() === [$this->folder()] => 'keep',
            default => 'move',
        };
    }

    /** Where the archive belongs, e.g. "daily/2026-12-15" or "protected/2026-12-15_forever"; null = nowhere. */
    public function folder(): ?string
    {
        if ($this->protection !== null) {
            return $this->protection->folder($this->archive->date);
        }

        return $this->tier === null ? null : $this->tier->value.'/'.$this->archive->date->format('Y-m-d');
    }
}

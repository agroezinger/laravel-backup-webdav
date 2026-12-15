<?php

namespace Agroezinger\BackupWebdav\Rotation;

use Agroezinger\BackupWebdav\Enums\RotationTier;

/** What happens to one archive. */
final readonly class RotationStep
{
    public function __construct(
        public RemoteArchive $archive,
        /** null = delete */
        public ?RotationTier $tier,
        /** Not complete: left alone, nothing is moved or deleted. */
        public bool $skipped = false,
    ) {}

    public function action(): string
    {
        return match (true) {
            $this->skipped => 'skip',
            $this->tier === null => 'delete',
            $this->archive->directories() === [$this->folder()] => 'keep',
            default => 'move',
        };
    }

    /** Where the archive belongs, e.g. "daily/2026-12-15"; null = nowhere. */
    public function folder(): ?string
    {
        return $this->tier === null ? null : $this->tier->value.'/'.$this->archive->date->format('Y-m-d');
    }
}

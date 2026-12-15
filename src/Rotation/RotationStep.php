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
            $this->archive->directories() === [$this->tier->value] => 'keep',
            default => 'move',
        };
    }
}

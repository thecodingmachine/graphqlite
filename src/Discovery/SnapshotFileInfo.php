<?php

declare(strict_types=1);

namespace TheCodingMachine\GraphQLite\Discovery;

use SplFileInfo;

/**
 * A file of {@see SnapshotFileFinder}, which has already looked whether PHP can read it.
 *
 * The class finder asks this of every PHP file, and doesn't have to look a second time.
 *
 * @internal
 */
final class SnapshotFileInfo extends SplFileInfo
{
    public function __construct(
        string $file,
        private readonly bool $isReadable,
    ) {
        parent::__construct($file);
    }

    public function isReadable(): bool
    {
        return $this->isReadable;
    }
}

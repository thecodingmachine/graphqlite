<?php

declare(strict_types=1);

namespace TheCodingMachine\GraphQLite\Discovery;

use Closure;
use SplFileInfo;

/**
 * A file of {@see SnapshotFileFinder} that tells it whether the class finder could read the file.
 *
 * The class finder asks this of every PHP file, so the file finder doesn't have to look a second time.
 *
 * @internal
 */
final class SnapshotFileInfo extends SplFileInfo
{
    /** @param Closure(string, bool): void $onReadabilityChecked */
    public function __construct(
        private readonly string $file,
        private readonly Closure $onReadabilityChecked,
    ) {
        parent::__construct($file);
    }

    public function isReadable(): bool
    {
        // A directory that has taken the place of the file is readable too.
        $isReadable = parent::isReadable() && ! $this->isDir();
        ($this->onReadabilityChecked)($this->file, $isReadable);

        return $isReadable;
    }
}

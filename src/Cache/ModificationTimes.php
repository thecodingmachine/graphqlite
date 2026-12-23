<?php

declare(strict_types=1);

namespace TheCodingMachine\GraphQLite\Cache;

use function is_dir;
use function is_file;
use function Safe\filemtime;

/**
 * Remembers the modification time of each file or directory it is asked about, so that one schema build stats it once.
 *
 * Make a new one for each build. An edit made after a file was first asked about is only seen by the next one.
 *
 * @unstable See https://graphqlite.thecodingmachine.io/docs/semver.html
 */
final class ModificationTimes
{
    /** @var array<string, int|false> */
    private array $times = [];

    /** Returns false for a missing file or directory. */
    public function of(string $path): int|false
    {
        return $this->times[$path] ??= is_file($path) || is_dir($path) ? filemtime($path) : false;
    }

    /** Same as {@see of()}, but looks again for a file remembered as missing, which the build may have written since. */
    public function ofExisting(string $file): int|false
    {
        if ($this->of($file) === false) {
            unset($this->times[$file]);
        }

        return $this->of($file);
    }
}

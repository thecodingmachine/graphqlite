<?php

declare(strict_types=1);

namespace TheCodingMachine\GraphQLite\Discovery;

/**
 * A class finder that can tell whether its list of files is still the same without being iterated
 *
 * @unstable See https://graphqlite.thecodingmachine.io/docs/semver.html
 */
interface VersionedClassFinder extends ClassFinder
{
    /**
     * Changes whenever a file may have been added to or removed from what the finder offers; null when it cannot tell.
     *
     * It may only be known once the finder has been iterated to the end, so ask again after a null.
     * Path filter does not affect the version.
     */
    public function filesVersion(): string|null;
}

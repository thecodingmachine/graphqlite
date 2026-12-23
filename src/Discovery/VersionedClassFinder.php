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
     * A file that is edited, replaced by one of the same name, or made unreadable doesn't have to change it.
     *
     * It may only be known once the finder has been iterated to the end, so ask again after a null. It turns null when
     * a file of the list is found missing or unreadable while iterating.
     * Path filter does not affect the version.
     */
    public function filesVersion(): string|null;
}

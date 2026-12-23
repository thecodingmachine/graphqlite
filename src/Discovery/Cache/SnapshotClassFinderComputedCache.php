<?php

declare(strict_types=1);

namespace TheCodingMachine\GraphQLite\Discovery\Cache;

use Psr\SimpleCache\CacheInterface;
use ReflectionClass;
use TheCodingMachine\GraphQLite\Cache\FilesSnapshot;
use TheCodingMachine\GraphQLite\Cache\ModificationTimes;
use TheCodingMachine\GraphQLite\Discovery\ClassFinder;
use TheCodingMachine\GraphQLite\Discovery\VersionedClassFinder;
use WeakMap;

use function array_diff_key;
use function array_keys;
use function realpath;
use function sprintf;

/**
 * Provides cache for a {@see ClassFinder} based on a {@see filemtime()}.
 *
 * For example, if you want to "scan" the codebase using class finder to find all enums, you may simply
 * iterate over the class finder and see if there any classes that return `true` from `enum_exists()` check.
 * In production, you can simply cache the result of this operation and on subsequent calls you won't
 * have to iterate over all the classes again; you'll have a complete list of enums already in cache.
 *
 * However, in a development environment you'll usually only change a couple of classes at a time. So you have two options:
 *   1. remove the cache manually or wait for it's expiration
 *   2. not use a cache at all
 *
 * Both options are suboptimal, so to make the developer experience better, this class exists. Basically it does this:
 *   - if no cache exists, it iterates over the whole class finder and returns all reflection that match the filter
 *   - if cache does exist, it only iterates over changed classes
 *   - if the finder is a {@see VersionedClassFinder} and its list of files is still the same, it is only iterated
 *     when one of these files has changed
 *
 * When given {@see ModificationTimes}, make a new one for each schema build: the classes of changed files are then
 * remembered for the life of the instance.
 *
 * @phpstan-type Entry array{dependencies: FilesSnapshot, matching: false}|array{dependencies: FilesSnapshot, matching: true, data: mixed}
 */
class SnapshotClassFinderComputedCache implements ClassFinderComputedCache
{
    /** @var WeakMap<ClassFinder, array<string, list<ReflectionClass<object>>>> Classes by path of the changed file */
    private readonly WeakMap $changedClasses;

    public function __construct(
        private readonly CacheInterface $cache,
        private readonly ModificationTimes|null $modificationTimes = null,
    )
    {
        /** @var WeakMap<ClassFinder, array<string, list<ReflectionClass<object>>>> $changedClasses */
        $changedClasses = new WeakMap();
        $this->changedClasses = $changedClasses;
    }

    /**
     * @param callable(ReflectionClass<object>): TEntry $map
     * @param callable(array<string, TEntry>): TReturn $reduce
     *
     * @return TReturn
     *
     * @template TEntry of mixed
     * @template TReturn of mixed
     */
    public function compute(
        ClassFinder $classFinder,
        string $key,
        callable $map,
        callable $reduce,
    ): mixed
    {
        $key = sprintf('%s.%s.versionedEntries', $key, $classFinder->hash());
        /** @var array{version: string|null, entries: array<string, Entry>} $previous */
        $previous = $this->cache->get($key) ?? ['version' => null, 'entries' => []];
        $version = $classFinder instanceof VersionedClassFinder ? $classFinder->filesVersion() : null;

        $entries = $version !== null && $version === $previous['version'] ?
            $this->refreshedEntries($classFinder, $key, $map, $version, $previous['entries']) :
            $this->entries($classFinder, $key, $map, $version, $previous);

        $result = [];

        foreach ($entries as $filename => $entry) {
            if (! $entry['matching']) {
                continue;
            }

            $result[$filename] = $entry['data'];
        }

        /** @phpstan-ignore argument.type */
        return $reduce($result);
    }

    /**
     * Checks the known files without iterating the finder, other than for the ones that have changed.
     *
     * @param callable(ReflectionClass<object>): mixed $map
     * @param array<string, Entry> $entries
     *
     * @return array<string, Entry>
     */
    private function refreshedEntries(
        ClassFinder $classFinder,
        string $key,
        callable $map,
        string $version,
        array $entries,
    ): array
    {
        $changedFiles = [];

        foreach ($entries as $filename => $entry) {
            if (! $entry['dependencies']->changed($this->modificationTimes)) {
                continue;
            }

            $changedFiles[$filename] = true;
        }

        if ($changedFiles === []) {
            return $entries;
        }

        $classes = $this->changedClasses($classFinder, $changedFiles);

        foreach (array_keys($changedFiles) as $filename) {
            // The finder doesn't offer this file anymore, so the next build has to go through all of them.
            if (! isset($classes[$filename])) {
                unset($entries[$filename]);
                $version = null;

                continue;
            }

            $entries[$filename] = $this->nonMatchingEntry($filename);

            foreach ($classes[$filename] as $classReflection) {
                $entries[$filename] = $this->matchingEntry($classReflection, $map);
            }
        }

        $this->cache->set($key, ['version' => $version, 'entries' => $entries]);

        return $entries;
    }

    /**
     * The classes found in the changed files, by path. A path is missing when the finder doesn't offer it.
     *
     * @param array<string, true> $changedFiles
     *
     * @return array<string, list<ReflectionClass<object>>>
     */
    private function changedClasses(ClassFinder $classFinder, array $changedFiles): array
    {
        /** @var array<string, list<ReflectionClass<object>>> $classes */
        $classes = $this->changedClasses[$classFinder] ?? [];
        $missingFiles = array_diff_key($changedFiles, $classes);

        if ($missingFiles === []) {
            return $classes;
        }

        $offeredPaths = [];

        $filteredClassFinder = $classFinder->withPathFilter(static function (string $filename) use (&$classes, &$offeredPaths, $missingFiles) {
            if (! isset($missingFiles[$filename])) {
                return false;
            }

            $classes[$filename] ??= [];
            $realPath = realpath($filename);
            $offeredPaths[$realPath === false ? $filename : $realPath] = $filename;

            return true;
        });

        foreach ($filteredClassFinder as $classReflection) {
            $classes[$this->offeredPath($classReflection, $offeredPaths)][] = $classReflection;
        }

        // Without shared times the instance may be used for more than one build, and the files may change in between.
        if ($this->modificationTimes !== null) {
            $this->changedClasses->offsetSet($classFinder, $classes);
        }

        return $classes;
    }

    /**
     * Goes through all the files of the finder.
     *
     * @param callable(ReflectionClass<object>): mixed $map
     * @param string|null $version The version of the finder before it is iterated
     * @param array{version: string|null, entries: array<string, Entry>} $previous
     *
     * @return array<string, Entry>
     */
    private function entries(
        ClassFinder $classFinder,
        string $key,
        callable $map,
        string|null $version,
        array $previous,
    ): array
    {
        $previousEntries = $previous['entries'];
        $entries = [];
        $offeredPaths = [];

        // The size of the cache may be huge, so let's avoid writes when unnecessary.
        $changed = false;

        $filteredClassFinder = $classFinder->withPathFilter(function (string $filename) use (&$entries, &$offeredPaths, &$changed, $previousEntries) {
            $entry = $previousEntries[$filename] ?? null;
            $realPath = realpath($filename);

            // If there's no entry in cache for this filename (new file or previously uncached),
            // if the file has been modified since caching, or if a link now leads to another file,
            // we'll try to autoload the class and collect the cached information (again).
            if (
                ! $entry
                || ($realPath !== false && ! $entry['dependencies']->includes($realPath))
                || $entry['dependencies']->changed($this->modificationTimes)
            ) {
                // In case this file isn't a class, or doesn't match the provided namespace filter,
                // it will not be emitted in the iterator and won't reach the `foreach()` below.
                // So to avoid iterating over these files again, we'll mark them as non-matching.
                // If they are matching, it'll be overwritten in the `foreach` loop below.
                // A file offered once for each of its classes may already be there as matching.
                $entries[$filename] ??= $this->nonMatchingEntry($filename);
                $offeredPaths[$realPath === false ? $filename : $realPath] = $filename;

                $changed = true;

                return true;
            }

            $entries[$filename] = $entry;

            return false;
        });

        foreach ($filteredClassFinder as $classReflection) {
            $filename = $this->offeredPath($classReflection, $offeredPaths);

            $entries[$filename] = $this->matchingEntry($classReflection, $map);

            $changed = true;
        }

        // The finder may only know its version now that it has been iterated. One it knew before is kept, as a file
        // added since then may be missing from the entries. A listed file that turned out to be missing leaves none.
        if ($classFinder instanceof VersionedClassFinder) {
            $versionOnceIterated = $classFinder->filesVersion();
            $version = $versionOnceIterated === null ? null : $version ?? $versionOnceIterated;
        }

        if ($changed || $version !== $previous['version']) {
            $this->cache->set($key, ['version' => $version, 'entries' => $entries]);
        }

        return $entries;
    }

    /**
     * A class reports the real path of its file, which isn't the one offered by the finder when it goes through a link.
     *
     * @param ReflectionClass<object> $classReflection
     * @param array<string, string> $offeredPaths Offered paths by real path
     */
    private function offeredPath(ReflectionClass $classReflection, array $offeredPaths): string
    {
        $filename = (string) $classReflection->getFileName();

        return $offeredPaths[$filename] ?? $filename;
    }

    /**
     * Goes by the real path, as the entry of a class does.
     *
     * @return array{dependencies: FilesSnapshot, matching: false}
     */
    private function nonMatchingEntry(string $filename): array
    {
        $realPath = realpath($filename);

        return [
            'dependencies' => FilesSnapshot::for([$realPath === false ? $filename : $realPath], $this->modificationTimes),
            'matching' => false,
        ];
    }

    /**
     * @param ReflectionClass<object> $classReflection
     * @param callable(ReflectionClass<object>): mixed $map
     *
     * @return array{dependencies: FilesSnapshot, matching: true, data: mixed}
     */
    private function matchingEntry(ReflectionClass $classReflection, callable $map): array
    {
        return [
            'data' => $map($classReflection),
            'dependencies' => FilesSnapshot::forClass($classReflection, true, $this->modificationTimes),
            'matching' => true,
        ];
    }
}

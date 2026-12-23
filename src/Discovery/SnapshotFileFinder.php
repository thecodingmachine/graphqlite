<?php

declare(strict_types=1);

namespace TheCodingMachine\GraphQLite\Discovery;

use Composer\Autoload\ClassLoader;
use FilesystemIterator;
use Kcs\ClassFinder\FileFinder\FileFinderInterface;
use Kcs\ClassFinder\PathNormalizer;
use Psr\SimpleCache\CacheInterface;
use RecursiveCallbackFilterIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;
use TheCodingMachine\GraphQLite\Cache\ModificationTimes;

use function array_keys;
use function assert;
use function clearstatcache;
use function dirname;
use function hash;
use function in_array;
use function is_dir;
use function is_file;
use function is_link;
use function is_readable;
use function ksort;
use function md5;
use function realpath;
use function Safe\glob;
use function serialize;
use function sort;
use function str_ends_with;
use function strtolower;
use function time;

/**
 * Finds the same files as {@see \Kcs\ClassFinder\FileFinder\DefaultFileFinder}, and only walks the directories again
 * when the modification time of one of them has moved, a link leads somewhere else, or a file that couldn't be read
 * now can.
 *
 * Make a new one for each schema build: the list is checked once, then stays the same for the life of the instance.
 *
 * Only patterns of the form `directory/*` are supported, the only ones the class finder searches for.
 *
 * @internal
 */
final class SnapshotFileFinder implements FileFinderInterface
{
    private const AUTOLOAD_MAPS = [
        'autoload_classmap.php',
        'autoload_files.php',
        'autoload_namespaces.php',
        'autoload_psr4.php',
        'autoload_static.php',
    ];

    /** In seconds. Some filesystems only keep even seconds, and a mounted one may have a clock that runs behind. */
    private const TIME_MARGIN = 2;

    private readonly string $cacheKey;

    private bool $loaded = false;

    private string $loaders = '';

    /** @var array<string, int|false> Modification times of the autoload maps, false for a missing one */
    private array $mapTimes = [];

    /** @var array<string, int|false> Modification times of the directories, false for a missing one */
    private array $directoryTimes = [];

    /** @var array<string, string|false> Real paths of the searched directories and of links, false for a missing one */
    private array $realPaths = [];

    /** @var array<string, list<string>> Files per searched pattern */
    private array $files = [];

    private string|null $version = null;

    /** Taken before the first directory is read */
    private int $walkedAt = 0;

    /** @var array<string, true> PHP files the class finder skips, by path. Making one readable moves no time. */
    private array $unreadableFiles = [];

    /** Whether a file turned out to have gone, or to have become readable or unreadable, since the list was made */
    private bool $isOutdated = false;

    /** @param ClassLoader $loader The one the class finder searches, which Composer doesn't list without a vendor directory */
    public function __construct(
        private readonly CacheInterface $cache,
        string $hash,
        private readonly ModificationTimes $modificationTimes,
        private readonly ClassLoader $loader,
    ) {
        $this->cacheKey = 'classFinderFiles.' . $hash;
    }

    /** @inheritDoc */
    public function search(string $pattern): iterable
    {
        $this->load();

        if (! isset($this->files[$pattern])) {
            $this->version = null;
            $this->files[$pattern] = $this->walk($pattern);
        }

        $onReadabilityChecked = $this->compareReadability(...);

        foreach ($this->files[$pattern] as $file) {
            yield $file => new SnapshotFileInfo($file, $onReadabilityChecked);
        }
    }

    /**
     * Identifies the files, however recent they are and whatever the times of their directories.
     *
     * Returns null until every pattern has been searched, unless a stored list tells which ones there are. Also null
     * when a file turns out to have gone or become unreadable since the list was made, or when an autoload map could
     * still change without being noticed.
     *
     * A listed file that becomes unreadable moves no time. It is still offered until the finder has been iterated
     * again, and loading its class fails.
     */
    public function version(): string|null
    {
        $this->load();

        return $this->version;
    }

    /**
     * Stores the list, unless a directory has changed too recently for its time to be trusted. To be called once every
     * pattern has been searched, as a partial list would hide files.
     */
    public function save(): void
    {
        $this->load();

        if ($this->version !== null || $this->isOutdated || ! $this->canTrust($this->mapTimes)) {
            return;
        }

        $this->version = $this->filesHash();

        if (! $this->canTrust($this->directoryTimes)) {
            return;
        }

        $this->cache->set($this->cacheKey, [
            'version' => $this->version,
            'loaders' => $this->loaders,
            'mapTimes' => $this->mapTimes,
            'directoryTimes' => $this->directoryTimes,
            'realPaths' => $this->realPaths,
            'files' => $this->files,
            'unreadableFiles' => $this->unreadableFiles,
        ]);
    }

    /**
     * Leaves out the times of the directories, which also move when a file is replaced by one of the same name. The
     * order in which a directory lists its files may change then too.
     */
    private function filesHash(): string
    {
        $realPaths = $this->realPaths;
        ksort($realPaths);

        $filesPerPattern = $this->files;
        ksort($filesPerPattern);

        foreach ($filesPerPattern as &$files) {
            sort($files);
        }

        $unreadableFiles = $this->unreadableFiles;
        ksort($unreadableFiles);

        return md5(serialize([$this->loaders, $this->mapTimes, $realPaths, $filesPerPattern, $unreadableFiles]));
    }

    private function load(): void
    {
        if ($this->loaded) {
            return;
        }

        $this->loaded = true;
        $this->walkedAt = time();
        $this->loaders = $this->loadersHash();

        // PHP remembers the last path it looked at and where links lead, which would hide a change in a process that
        // serves many requests.
        clearstatcache(true);

        /** @var array{version: string, loaders: string, mapTimes: array<string, int|false>, directoryTimes: array<string, int|false>, realPaths: array<string, string|false>, files: array<string, list<string>>, unreadableFiles: array<string, true>}|null $record */
        $record = $this->cache->get($this->cacheKey);

        $isOfSameLoaders = $record !== null && $record['loaders'] === $this->loaders;

        if (
            $isOfSameLoaders
            && ! $this->moved($record['mapTimes'] + $record['directoryTimes'], $record['realPaths'], $record['unreadableFiles'])
        ) {
            $this->version = $record['version'];
            $this->mapTimes = $record['mapTimes'];
            $this->directoryTimes = $record['directoryTimes'];
            $this->realPaths = $record['realPaths'];
            $this->files = $record['files'];
            $this->unreadableFiles = $record['unreadableFiles'];

            return;
        }

        foreach (ClassLoader::getRegisteredLoaders() as $vendorDir => $loader) {
            foreach (self::AUTOLOAD_MAPS as $map) {
                $path = $vendorDir . '/composer/' . $map;
                $this->mapTimes[$path] = $this->modificationTimes->of($path);
            }
        }

        if (! $isOfSameLoaders) {
            return;
        }

        // The same loaders are searched for the same patterns, so the version can be known before the finder is iterated.
        foreach (array_keys($record['files']) as $pattern) {
            $this->files[$pattern] = $this->walk($pattern);
        }

        $this->save();
    }

    /**
     * What the loaders hold, on top of the times of their maps: a loader can be given a directory at run time, and one
     * loaded before a `composer dump-autoload` still holds the previous maps.
     */
    private function loadersHash(): string
    {
        $registeredLoaders = ClassLoader::getRegisteredLoaders();
        $loaders = [];

        if (! in_array($this->loader, $registeredLoaders, true)) {
            $registeredLoaders[''] = $this->loader;
        }

        foreach ($registeredLoaders as $vendorDir => $loader) {
            $loaders[$vendorDir] = [
                $loader->getPrefixesPsr4(),
                $loader->getPrefixes(),
                $loader->getFallbackDirsPsr4(),
                $loader->getFallbackDirs(),
                $loader->getClassMap(),
                $loader->isClassMapAuthoritative(),
            ];
        }

        // This runs for every build, and a large class map takes several times as long with md5.
        return hash('xxh128', serialize($loaders));
    }

    /**
     * @param array<string, int|false> $times
     * @param array<string, string|false> $realPaths
     * @param array<string, true> $unreadableFiles
     */
    private function moved(array $times, array $realPaths, array $unreadableFiles): bool
    {
        foreach (array_keys($unreadableFiles) as $file) {
            if (is_readable($file)) {
                return true;
            }
        }

        // A link can be pointed at another directory with the same time, and its target can go and come back.
        foreach ($realPaths as $path => $realPath) {
            if ($realPath !== realpath($path)) {
                return true;
            }
        }

        foreach ($times as $path => $time) {
            if ($time !== $this->modificationTimes->of($path)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Times have a resolution of one second at best, so a file added right after the walk may not move them.
     *
     * @param array<string, int|false> $times
     */
    private function canTrust(array $times): bool
    {
        foreach ($times as $time) {
            if ($time !== false && $time >= $this->walkedAt - self::TIME_MARGIN) {
                return false;
            }
        }

        return true;
    }

    /** @return list<string> */
    private function walk(string $pattern): array
    {
        $files = [];

        // The time of a directory is always recorded before it is read, so that a file added in between moves it.
        $root = dirname($pattern);
        $this->recordTime($root);
        $this->recordRealPath($root);

        foreach (glob($pattern) as $path) {
            if (is_link($path)) {
                $this->recordRealPath($path);
            }

            if (is_file($path)) {
                $files[] = $this->foundFile($path);

                continue;
            }

            $this->recordTime($path);

            if (! is_dir($path)) {
                continue;
            }

            $children = new RecursiveIteratorIterator(
                new RecursiveCallbackFilterIterator(
                    new RecursiveDirectoryIterator($path, FilesystemIterator::SKIP_DOTS | FilesystemIterator::FOLLOW_SYMLINKS),
                    static fn (SplFileInfo $child): bool => $child->getBasename()[0] !== '.',
                ),
                RecursiveIteratorIterator::SELF_FIRST,
            );

            foreach ($children as $childPath => $child) {
                assert($child instanceof SplFileInfo);
                if ($child->isLink()) {
                    $this->recordRealPath($childPath);
                }

                if ($child->isFile()) {
                    $files[] = $this->foundFile($childPath);
                } else {
                    // A directory, or a link whose target is missing and may appear later.
                    $this->recordTime($childPath);
                }
            }
        }

        return $files;
    }

    private function foundFile(string $path): string
    {
        $file = PathNormalizer::resolvePath($path);

        if (str_ends_with(strtolower($file), '.php') && ! is_readable($file)) {
            $this->unreadableFiles[$file] = true;
        }

        return $file;
    }

    private function compareReadability(string $file, bool $isReadable): void
    {
        if ($this->isOutdated || $isReadable !== isset($this->unreadableFiles[$file])) {
            return;
        }

        $this->isOutdated = true;
        $this->version = null;

        // No time has to move for this, so the next build would go by the same list again.
        $this->cache->delete($this->cacheKey);
    }

    private function recordRealPath(string $path): void
    {
        $this->realPaths[$path] = realpath($path);
    }

    private function recordTime(string $path): void
    {
        $this->directoryTimes[$path] = $this->modificationTimes->of($path);
    }
}

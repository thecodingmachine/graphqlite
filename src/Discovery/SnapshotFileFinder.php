<?php

declare(strict_types=1);

namespace TheCodingMachine\GraphQLite\Discovery;

use Composer\Autoload\ClassLoader;
use DirectoryIterator;
use FilesystemIterator;
use Kcs\ClassFinder\FileFinder\FileFinderInterface;
use Psr\SimpleCache\CacheInterface;
use RecursiveDirectoryIterator;
use TheCodingMachine\GraphQLite\Cache\ModificationTimes;
use UnexpectedValueException;

use function array_intersect_key;
use function array_keys;
use function array_push;
use function clearstatcache;
use function dirname;
use function hash;
use function in_array;
use function is_dir;
use function is_executable;
use function is_link;
use function is_readable;
use function md5;
use function realpath;
use function serialize;
use function sort;
use function str_contains;
use function str_ends_with;
use function strtolower;
use function time;

use const DIRECTORY_SEPARATOR;
use const SORT_STRING;

/**
 * Finds the same PHP files as {@see \Kcs\ClassFinder\FileFinder\DefaultFileFinder}, and only looks at each of them again
 * when the names in one of the directories have changed, a link leads somewhere else, or a file that couldn't be read
 * now can.
 *
 * The names are compared rather than the modification time of the directory, which a filesystem shared with a container
 * can keep reporting as unchanged for minutes.
 *
 * Make a new one for each schema build: each directory is read once, then the list stays the same for the life of the
 * instance.
 *
 * Only patterns of the form `directory/*` are supported, the only ones the class finder searches for.
 *
 * @internal
 *
 * @phpstan-type Names list<string>|false
 * @phpstan-type Record array{version: string, loaders: string, mapTimes: array<string, int|false>, directories: array<string, Names>, realPaths: array<string, string|false>, files: array<string, list<string>>, unreadableFiles: array<string, true>}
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

    /**
     * How long ago, in seconds, an autoload map must have been written for its time to be trusted. Some filesystems
     * only keep even seconds, and a mounted one may have a clock that runs behind.
     */
    private const MAP_TIME_MARGIN = 2;

    private readonly string $cacheKey;

    private bool $loaded = false;

    /** Taken before the times of the autoload maps */
    private int $loadedAt = 0;

    private string $loaders = '';

    /** @var array<string, int|false> Modification times of the autoload maps, false for a missing one */
    private array $mapTimes = [];

    /** @var array<string, Names> What has been read by this instance, see {@see names()} */
    private array $names = [];

    /** @var array<string, Names> The names in the directories the files were found in, see {@see names()} */
    private array $directories = [];

    /** @var array<string, string|false> Real paths of the searched directories and of links, false for a missing one */
    private array $realPaths = [];

    /** @var array<string, list<string>> Files per searched pattern */
    private array $files = [];

    private string|null $version = null;

    /** @var array<string, true> PHP files the class finder skips, by path. Making one readable changes no name. */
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
        $this->cacheKey = 'classFinderDirectories.' . $hash;
    }

    /** @inheritDoc */
    public function search(string $pattern): iterable
    {
        $this->load();

        if (! isset($this->files[$pattern])) {
            $this->version = null;
            $this->files[$pattern] = $this->filesOf($pattern);
        }

        foreach ($this->files[$pattern] as $file) {
            // A directory that has taken the place of the file is readable too.
            $isReadable = is_readable($file) && ! is_dir($file);
            $this->compareReadability($file, $isReadable);

            yield $file => new SnapshotFileInfo($file, $isReadable);
        }
    }

    /**
     * Identifies the files, whatever else the directories hold.
     *
     * Returns null until every pattern has been searched, unless a stored list tells which ones there are. Also null
     * when a file turns out to have gone or become unreadable since the list was made, or when an autoload map could
     * still change without being noticed.
     *
     * A listed file that becomes unreadable changes no name. It is still offered until the finder has been iterated
     * again, and loading its class fails.
     */
    public function version(): string|null
    {
        $this->load();

        return $this->version;
    }

    /** Stores the list. To be called once every pattern has been searched, as a partial list would hide files. */
    public function save(): void
    {
        $this->load();

        if ($this->version !== null || $this->isOutdated || ! $this->canTrustMapTimes()) {
            return;
        }

        $this->version = $this->filesHash();
        $this->cache->set($this->cacheKey, [
            'version' => $this->version,
            'loaders' => $this->loaders,
            'mapTimes' => $this->mapTimes,
            'directories' => $this->directories,
            'realPaths' => $this->realPaths,
            'files' => $this->files,
            'unreadableFiles' => $this->unreadableFiles,
        ]);
    }

    /** Only the links that lead to one of the files count, as an editor or a tool may leave any other. */
    private function filesHash(): string
    {
        $pathsToFiles = [];

        foreach ($this->files as $files) {
            foreach ($files as $path) {
                while (! isset($pathsToFiles[$path])) {
                    $pathsToFiles[$path] = true;
                    $path = dirname($path);
                }
            }
        }

        $realPaths = array_intersect_key($this->realPaths, $pathsToFiles);

        return md5(serialize([$this->loaders, $this->mapTimes, $realPaths, $this->files, $this->unreadableFiles]));
    }

    private function load(): void
    {
        if ($this->loaded) {
            return;
        }

        $this->loaded = true;
        $this->loadedAt = time();
        $this->loaders = $this->loadersHash();

        // PHP remembers the last path it looked at and where links lead, which would hide a change in a process that
        // serves many requests.
        clearstatcache(true);

        foreach (ClassLoader::getRegisteredLoaders() as $vendorDir => $loader) {
            foreach (self::AUTOLOAD_MAPS as $map) {
                $path = $vendorDir . '/composer/' . $map;
                $this->mapTimes[$path] = $this->modificationTimes->of($path);
            }
        }

        $record = $this->storedRecord();
        $isOfSameLoaders = $record !== null && $record['loaders'] === $this->loaders;

        if ($isOfSameLoaders && ! $this->isStale($record)) {
            $this->version = $record['version'];
            $this->directories = $record['directories'];
            $this->realPaths = $record['realPaths'];
            $this->files = $record['files'];
            $this->unreadableFiles = $record['unreadableFiles'];

            return;
        }

        if (! $isOfSameLoaders) {
            return;
        }

        // The same loaders are searched for the same patterns, so the version can be known before the finder is iterated.
        foreach (array_keys($record['files']) as $pattern) {
            $this->files[$pattern] = $this->filesOf($pattern);
        }

        $this->save();
    }

    /** @return Record|null */
    private function storedRecord(): array|null
    {
        return $this->cache->get($this->cacheKey);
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

    /** @param Record $record */
    private function isStale(array $record): bool
    {
        foreach (array_keys($record['unreadableFiles']) as $file) {
            if (is_readable($file)) {
                return true;
            }
        }

        // A link can be pointed at another directory with the same names, and its target can go and come back.
        foreach ($record['realPaths'] as $path => $realPath) {
            if ($realPath !== realpath($path)) {
                return true;
            }
        }

        if ($record['mapTimes'] !== $this->mapTimes) {
            return true;
        }

        try {
            foreach ($record['directories'] as $directory => $names) {
                if ($names !== $this->names($directory)) {
                    return true;
                }
            }
        } catch (UnexpectedValueException) {
            // Making the list again fails too, unless it is a searched directory that isn't inside another one.
            return true;
        }

        return false;
    }

    /** Times have a resolution of one second at best, so a map written again right after may keep the same one. */
    private function canTrustMapTimes(): bool
    {
        foreach ($this->mapTimes as $time) {
            if ($time !== false && $time >= $this->loadedAt - self::MAP_TIME_MARGIN) {
                return false;
            }
        }

        return true;
    }

    /** @return list<string> */
    private function filesOf(string $pattern): array
    {
        $root = dirname($pattern);
        $this->realPaths[$root] = realpath($root);

        return $this->filesIn($root, $this->namesInRoot($root));
    }

    /**
     * Goes by the names that are stored with the files, and never asks whether a file still exists. A shared filesystem
     * may go on saying that it does for a moment after it was deleted.
     *
     * @param Names $names
     *
     * @return list<string>
     */
    private function filesIn(string $directory, array|false $names): array
    {
        $files = [];
        $this->directories[$directory] = $names;

        foreach ($names === false ? [] : $names as $name) {
            $path = $directory . DIRECTORY_SEPARATOR . $name;

            if (is_link($path)) {
                $this->realPaths[$path] = realpath($path);

                // The target may appear later, which changes the real path.
                if ($this->realPaths[$path] === false) {
                    continue;
                }
            }

            if (str_ends_with(strtolower($name), '.php') && ! is_dir($path)) {
                $files[] = $path;

                if (! is_readable($path)) {
                    $this->unreadableFiles[$path] = true;
                }

                continue;
            }

            // A file can be replaced by a directory of the same name, so it is recorded as one without names. That isn't
            // needed for a name with a dot, which can't be part of a namespace.
            if (str_contains($name, '.') && ! is_dir($path)) {
                continue;
            }

            $namesInside = $this->names($path);

            if ($namesInside !== false && ! is_executable($path) && is_readable($path)) {
                $this->failOnSubdirectory($path);
            }

            array_push($files, ...$this->filesIn($path, $namesInside));
        }

        return $files;
    }

    /**
     * Fails on the first directory inside one that can be listed but not entered. There, is_dir() says no to everything
     * and only the listing itself tells a directory from a file. On some systems, such as macOS, PHP leaves that out.
     *
     * @throws UnexpectedValueException
     */
    private function failOnSubdirectory(string $directory): void
    {
        $entries = new RecursiveDirectoryIterator($directory, FilesystemIterator::SKIP_DOTS | FilesystemIterator::FOLLOW_SYMLINKS);

        foreach ($entries as $entry) {
            if ($entries->getFilename()[0] === '.' || ! $entries->hasChildren()) {
                continue;
            }

            $entries->getChildren();
        }
    }

    /**
     * Same as {@see names()} for a searched directory, but false when PHP isn't allowed to read it. The default finder
     * finds nothing there either, and only fails on the directories inside it.
     *
     * @return Names
     */
    private function namesInRoot(string $directory): array|false
    {
        try {
            return $this->names($directory);
        } catch (UnexpectedValueException) {
            return false;
        }
    }

    /**
     * The names in a directory, without the hidden ones, or false when it is a file, has gone, or is inside a directory
     * that can't be entered. Sorted, as a filesystem may return them in another order each time.
     *
     * @return Names
     *
     * @throws UnexpectedValueException When PHP isn't allowed to read the directory.
     */
    private function names(string $directory): array|false
    {
        if (isset($this->names[$directory])) {
            return $this->names[$directory];
        }

        $names = [];

        try {
            foreach (new DirectoryIterator($directory) as $file) {
                $name = $file->getFilename();

                if ($name[0] === '.') {
                    continue;
                }

                $names[] = $name;
            }
        } catch (UnexpectedValueException $exception) {
            if ($this->isUnreadableDirectory($directory)) {
                throw $exception;
            }

            return $this->names[$directory] = false;
        }

        sort($names, SORT_STRING);

        return $this->names[$directory] = $names;
    }

    /**
     * Whether a directory that failed to open is there. A shared filesystem may go on saying that a deleted one is, but
     * then it says that it is readable too.
     */
    private function isUnreadableDirectory(string $path): bool
    {
        clearstatcache();

        // In this order, as the filesystem may notice in between that the directory has gone.
        return ! is_readable($path) && is_dir($path);
    }

    private function compareReadability(string $file, bool $isReadable): void
    {
        if ($this->isOutdated || $isReadable !== isset($this->unreadableFiles[$file])) {
            return;
        }

        $this->isOutdated = true;
        $this->version = null;

        // No name has to change for this, so the next build would go by the same list again.
        $this->cache->delete($this->cacheKey);
    }
}

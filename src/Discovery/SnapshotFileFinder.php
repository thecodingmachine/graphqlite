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

use function assert;
use function clearstatcache;
use function dirname;
use function is_dir;
use function is_file;
use function md5;
use function Safe\glob;
use function serialize;
use function time;

/**
 * Finds the same files as {@see \Kcs\ClassFinder\FileFinder\DefaultFileFinder}, and only walks the directories again
 * when the modification time of one of them has moved.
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

    private readonly string $cacheKey;

    private bool $loaded = false;

    private string $loaders = '';

    /** @var array<string, int|false> Modification times of the directories and autoload maps, false for a missing one */
    private array $times = [];

    /** @var array<string, list<string>> Files per searched pattern */
    private array $files = [];

    private string|null $version = null;

    /** Taken before the first directory is read */
    private int $walkedAt = 0;

    public function __construct(
        private readonly CacheInterface $cache,
        string $hash,
        private readonly ModificationTimes $modificationTimes,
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

        foreach ($this->files[$pattern] as $file) {
            yield $file => new SplFileInfo($file);
        }
    }

    /** Returns null until every pattern has been searched, or when a file could still be added without being noticed. */
    public function version(): string|null
    {
        $this->load();

        return $this->version;
    }

    /** Stores the list. To be called once every pattern has been searched, as a partial list would hide files. */
    public function save(): void
    {
        $this->load();

        if ($this->version !== null || ! $this->canTrustTimes()) {
            return;
        }

        $this->version = md5(serialize([$this->loaders, $this->times, $this->files]));

        $this->cache->set($this->cacheKey, [
            'version' => $this->version,
            'loaders' => $this->loaders,
            'times' => $this->times,
            'files' => $this->files,
        ]);
    }

    private function load(): void
    {
        if ($this->loaded) {
            return;
        }

        $this->loaded = true;
        $this->walkedAt = time();
        $this->loaders = $this->loadersHash();

        // PHP remembers the last path it looked at, which would hide a change in a process that serves many requests.
        clearstatcache();

        /** @var array{version: string, loaders: string, times: array<string, int|false>, files: array<string, list<string>>}|null $record */
        $record = $this->cache->get($this->cacheKey);

        if ($record !== null && $record['loaders'] === $this->loaders && ! $this->moved($record['times'])) {
            $this->version = $record['version'];
            $this->times = $record['times'];
            $this->files = $record['files'];

            return;
        }

        foreach (ClassLoader::getRegisteredLoaders() as $vendorDir => $loader) {
            foreach (self::AUTOLOAD_MAPS as $map) {
                $this->recordTime($vendorDir . '/composer/' . $map);
            }
        }
    }

    /**
     * What the loaders hold, on top of the times of their maps: a loader can be given a directory at run time, and one
     * loaded before a `composer dump-autoload` still holds the previous maps.
     */
    private function loadersHash(): string
    {
        $loaders = [];

        foreach (ClassLoader::getRegisteredLoaders() as $vendorDir => $loader) {
            $loaders[$vendorDir] = [
                $loader->getPrefixesPsr4(),
                $loader->getPrefixes(),
                $loader->getFallbackDirsPsr4(),
                $loader->getFallbackDirs(),
                $loader->getClassMap(),
                $loader->isClassMapAuthoritative(),
            ];
        }

        return md5(serialize($loaders));
    }

    /** @param array<string, int|false> $times */
    private function moved(array $times): bool
    {
        foreach ($times as $path => $time) {
            if ($time !== $this->modificationTimes->of($path)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Times have a resolution of one second, so a file added later in the second of the walk would not move them.
     */
    private function canTrustTimes(): bool
    {
        foreach ($this->times as $time) {
            if ($time !== false && $time >= $this->walkedAt) {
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
        $this->recordTime(dirname($pattern));

        foreach (glob($pattern) as $path) {
            if (is_file($path)) {
                $files[] = PathNormalizer::resolvePath($path);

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
                if ($child->isFile()) {
                    $files[] = PathNormalizer::resolvePath($childPath);
                } else {
                    // A directory, or a link whose target is missing and may appear later.
                    $this->recordTime($childPath);
                }
            }
        }

        return $files;
    }

    private function recordTime(string $path): void
    {
        $this->times[$path] = $this->modificationTimes->of($path);
    }
}

<?php

declare(strict_types=1);

namespace TheCodingMachine\GraphQLite\Tests\Discovery\Cache;

use ArrayObject;
use Composer\Autoload\ClassLoader;
use FilesystemIterator;
use Kcs\ClassFinder\Finder\ComposerFinder;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Psr\SimpleCache\CacheInterface;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use ReflectionClass;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Cache\Adapter\FilesystemAdapter;
use Symfony\Component\Cache\Psr16Cache;
use TheCodingMachine\GraphQLite\Cache\FilesSnapshot;
use TheCodingMachine\GraphQLite\Cache\ModificationTimes;
use TheCodingMachine\GraphQLite\Discovery\Cache\SnapshotClassFinderComputedCache;
use TheCodingMachine\GraphQLite\Discovery\ClassFinder;
use TheCodingMachine\GraphQLite\Discovery\KcsClassFinder;
use TheCodingMachine\GraphQLite\Discovery\SnapshotFileFinder;
use TheCodingMachine\GraphQLite\Discovery\StaticClassFinder;
use TheCodingMachine\GraphQLite\Discovery\VersionedClassFinder;
use TheCodingMachine\GraphQLite\Tests\Discovery\ForgetsRegisteredLoaders;
use TheCodingMachine\GraphQLite\Tests\Fixtures\TestType;
use TheCodingMachine\GraphQLite\Tests\Fixtures\Types\FooExtendType;
use TheCodingMachine\GraphQLite\Tests\Fixtures\Types\FooType;
use TheCodingMachine\GraphQLite\Tests\Loggers\ExceptionLogger;
use Traversable;

use function array_keys;
use function array_map;
use function array_values;
use function clearstatcache;
use function is_readable;
use function iterator_to_array;
use function Safe\chmod;
use function Safe\file_get_contents;
use function Safe\file_put_contents;
use function Safe\filemtime;
use function Safe\mkdir;
use function Safe\realpath;
use function Safe\rename;
use function Safe\rmdir;
use function Safe\symlink;
use function Safe\touch;
use function Safe\unlink;
use function sys_get_temp_dir;
use function time;
use function uniqid;

#[CoversClass(SnapshotClassFinderComputedCache::class)]
class SnapshotClassFinderComputedCacheTest extends TestCase
{
    use ForgetsRegisteredLoaders;

    /** The files offered by the finder, and whether each declares a class */
    private const FILES = ['Base' => true, 'NoClass' => false, 'Child' => true, 'Other' => true];

    private Psr16Cache $cache;
    private string $namespace;
    private string $directory;

    /** @var ArrayObject<int, list<string>> Files accepted by the path filter, for each time a finder was iterated */
    private ArrayObject $iterations;

    /** @var list<string> Classes given to $map since the last build */
    private array $mapped = [];

    private int $timesMovedBack = 0;

    protected function setUp(): void
    {
        $this->cache = new Psr16Cache(new ArrayAdapter());
        $this->iterations = new ArrayObject();
        $this->directory = realpath(sys_get_temp_dir()) . '/' . uniqid('graphqlite', true);
        mkdir($this->directory);

        // Each test declares its own classes, as PHP can't declare one twice.
        $this->namespace = 'SnapshotComputedCache' . $this->name();
        $this->write('Base', 'interface Base {}');
        $this->write('Child', 'class Child implements Base {}');
        $this->write('Other', 'class Other {}');
        $this->write('NoClass', '');
    }

    protected function tearDown(): void
    {
        foreach ($this->paths() as $path => $file) {
            $file->isDir() ? rmdir($path) : unlink($path);
        }

        rmdir($this->directory);
    }

    public function testCachesIndividualEntriesSameList(): void
    {
        $arrayAdapter = new ArrayAdapter();
        $arrayAdapter->setLogger(new ExceptionLogger());
        $cache = new Psr16Cache($arrayAdapter);

        $classFinderComputedCache = new SnapshotClassFinderComputedCache($cache);

        $classList = [
            FooType::class,
            FooExtendType::class,
            TestType::class,
        ];
        [$result] = $classFinderComputedCache->compute(
            new StaticClassFinder($classList),
            'key',
            static fn (ReflectionClass $reflection) => $reflection->getShortName(),
            static fn (array $entries) => [array_values($entries)],
        );

        $this->assertSame([
            'FooType',
            'FooExtendType',
            'TestType',
        ], $result);

        [$result] = $classFinderComputedCache->compute(
            new StaticClassFinder($classList),
            'key',
            static fn (ReflectionClass $reflection) => self::fail('Should not be called.'),
            static fn (array $entries) => [array_values($entries)],
        );

        $this->assertSame([
            'FooType',
            'FooExtendType',
            'TestType',
        ], $result);

        $this->touch((new ReflectionClass(FooType::class))->getFileName());

        [$result] = $classFinderComputedCache->compute(
            new StaticClassFinder($classList),
            'key',
            static fn (ReflectionClass $reflection) => $reflection->getShortName() . ' Modified',
            static fn (array $entries) => [array_values($entries)],
        );

        $this->assertSame([
            'FooType Modified',
            'FooExtendType',
            'TestType',
        ], $result);
    }

    public function testDoesNotIterateVersionedFinderWhenNothingChanged(): void
    {
        $this->assertSame(['Base', 'Child', 'Other'], $this->build($this->finder()));
        $this->assertSame(['Base', 'Child', 'Other'], $this->mapped);
        $this->assertCount(1, $this->iterations);

        $this->assertSame(['Base', 'Child', 'Other'], $this->build($this->finder()));
        $this->assertSame([], $this->mapped);
        $this->assertCount(1, $this->iterations);
    }

    public function testMapsOnlyTheEditedFile(): void
    {
        $this->build($this->finder());
        $this->touch($this->path('Other'));

        $this->assertSame(['Base', 'Child', 'Other'], $this->build($this->finder()));
        $this->assertSame(['Other'], $this->mapped);
        $this->assertSame([$this->path('Other')], $this->iterations[1]);

        // The edit is now part of the cache.
        $this->build($this->finder());
        $this->assertSame([], $this->mapped);
        $this->assertCount(2, $this->iterations);
    }

    public function testMapsClassAgainWhenItsInterfaceChanged(): void
    {
        $this->build($this->finder());
        $this->touch($this->path('Base'));

        $this->assertSame(['Base', 'Child', 'Other'], $this->build($this->finder()));
        $this->assertSame(['Base', 'Child'], $this->mapped);
    }

    public function testEditedFileStopsAndStartsDeclaringAClass(): void
    {
        $this->build($this->finder());

        $this->touch($this->path('Child'));
        $withoutChild = ['Child' => false] + self::FILES;
        $this->assertSame(['Base', 'Other'], $this->build($this->finder($withoutChild)));
        $this->assertSame(['Base', 'Other'], $this->build($this->finder($withoutChild)));
        $this->assertCount(2, $this->iterations);

        $this->touch($this->path('Child'));
        $this->assertSame(['Base', 'Child', 'Other'], $this->build($this->finder()));
        $this->assertSame(['Child'], $this->mapped);
        $this->assertCount(3, $this->iterations);
    }

    public function testNewVersionGoesThroughAllFiles(): void
    {
        $this->build($this->finder());

        $withoutOther = self::FILES;
        unset($withoutOther['Other']);

        $this->assertSame(['Base', 'Child'], $this->build($this->finder($withoutOther, 'v2')));
        $this->assertSame([], $this->mapped);
        $this->assertCount(2, $this->iterations);

        $this->assertSame(['Base', 'Child'], $this->build($this->finder($withoutOther, 'v2')));
        $this->assertCount(2, $this->iterations);

        $this->assertSame(['Base', 'Child', 'Other'], $this->build($this->finder(version: 'v3')));
        $this->assertSame(['Other'], $this->mapped);
    }

    public function testUnknownVersionGoesThroughAllFiles(): void
    {
        $this->build($this->finder(version: null));
        $this->build($this->finder(version: null));

        $this->assertSame([], $this->mapped);
        $this->assertCount(2, $this->iterations);
    }

    public function testVersionKnownOnceIterated(): void
    {
        $this->build($this->finder(knowsVersionBeforeIteration: false));
        $this->build($this->finder());

        $this->assertCount(1, $this->iterations);
    }

    public function testChangedFileNoLongerOffered(): void
    {
        $this->build($this->finder());
        $this->touch($this->path('Other'));

        $withoutOther = self::FILES;
        unset($withoutOther['Other']);

        $this->assertSame(['Base', 'Child'], $this->build($this->finder($withoutOther)));

        // The version turned out not to tell the files, so they are all looked at again.
        $this->assertSame(['Base', 'Child', 'Other'], $this->build($this->finder()));
        $this->assertCount(3, $this->iterations);
    }

    public function testListsShareTheClassesOfChangedFiles(): void
    {
        $this->build($this->finder(), ['one', 'two', 'three']);
        $this->assertCount(3, $this->iterations);
        $this->touch($this->path('Other'));

        $this->assertSame(['Base', 'Child', 'Other'], $this->build($this->finder(), ['one', 'two', 'three']));
        $this->assertSame(['Other', 'Other', 'Other'], $this->mapped);
        $this->assertCount(4, $this->iterations);
    }

    public function testListsShareModificationTimes(): void
    {
        $this->build($this->finder(), ['one', 'two']);

        $mapped = [];
        $build = static function (SnapshotClassFinderComputedCache $computedCache, ClassFinder $finder, string $key) use (&$mapped): void {
            $computedCache->compute(
                $finder,
                $key,
                static function (ReflectionClass $class) use (&$mapped): void {
                    $mapped[] = $class->getShortName();
                },
                static fn (array $entries) => $entries,
            );
        };

        $computedCache = $this->computedCache();
        $build($computedCache, $this->finder(), 'one');
        $this->touch($this->path('Other'));

        // Only a second stat of the file could see the touch.
        $build($computedCache, $this->finder(), 'two');
        $this->assertSame([], $mapped);

        $build($this->computedCache(), $this->finder(), 'two');
        $this->assertSame(['Other'], $mapped);
    }

    public function testKeepsTheVersionKnownBeforeIteration(): void
    {
        $this->build($this->finder(versionOnceIterated: 'v2'));

        // A file added while the finder was iterated may be missing, so the list isn't one of the later version.
        $this->build($this->finder(version: 'v2'));
        $this->assertCount(2, $this->iterations);

        $this->build($this->finder(version: 'v2'));
        $this->assertCount(2, $this->iterations);
    }

    public function testIgnoresEntriesStoredWithoutAVersion(): void
    {
        $entry = ['dependencies' => FilesSnapshot::for([$this->path('Other')]), 'matching' => true, 'data' => 'Old'];
        $this->cache->set('key.hash.entries', [$this->path('Other') => $entry]);

        $this->assertSame(['Base', 'Child', 'Other'], $this->build($this->finder()));
        $this->assertSame(['Base', 'Child', 'Other'], $this->mapped);
        $this->assertArrayNotHasKey('version', $this->cache->get('key.hash.entries'));
    }

    public function testClassesOfChangedFilesAreNotSharedBetweenFinders(): void
    {
        $build = static fn (SnapshotClassFinderComputedCache $computedCache, ClassFinder $finder, string $key) => $computedCache->compute(
            $finder,
            $key,
            static fn (ReflectionClass $class) => $class->getShortName(),
            static fn (array $entries) => array_values($entries),
        );
        $withoutOther = ['Other' => false] + self::FILES;

        $build($this->computedCache(), $this->finder(), 'one');
        $build($this->computedCache(), $this->finder($withoutOther), 'two');
        $this->touch($this->path('Other'));

        $computedCache = $this->computedCache();
        $this->assertSame(['Base', 'Child', 'Other'], $build($computedCache, $this->finder(), 'one'));
        $this->assertSame(['Base', 'Child'], $build($computedCache, $this->finder($withoutOther), 'two'));
    }

    public function testClassesAreNotRememberedWithoutModificationTimes(): void
    {
        $computedCache = new SnapshotClassFinderComputedCache($this->cache);
        $build = static fn (ClassFinder $finder) => $computedCache->compute(
            $finder,
            'key',
            static fn (ReflectionClass $class) => $class->getShortName(),
            static fn (array $entries) => array_values($entries),
        );
        $finder = $this->finder();

        $build($finder);
        $this->touch($this->path('Other'));
        $build($finder);
        $this->touch($this->path('Other'));
        $build($finder);

        $this->assertSame([$this->path('Other')], $this->iterations[1]);
        $this->assertSame([$this->path('Other')], $this->iterations[2]);
    }

    public function testFileInTheClassMapForSeveralClasses(): void
    {
        $loader = new ClassLoader();
        $loader->addClassMap([
            $this->namespace . '\\Other' => $this->path('Other'),
            $this->namespace . '\\Missing' => $this->path('Other'),
        ]);
        $finder = new KcsClassFinder((new ComposerFinder($loader))->inNamespace($this->namespace), 'hash');

        $this->assertSame(['Other'], $this->build($finder));
        $this->assertSame(['Other'], $this->build($finder));
        $this->assertSame([], $this->mapped);
    }

    public function testClassReachedThroughALink(): void
    {
        $sources = $this->directory . '-src';
        mkdir($sources);
        symlink($this->directory, $sources . '/Link');
        $loader = new ClassLoader($sources . '/vendor');
        $loader->addPsr4($this->namespace . '\\', $sources . '/Link');
        $loader->register();

        try {
            $finder = fn () => new KcsClassFinder((new ComposerFinder($loader))->inNamespace($this->namespace), 'hash');
            $versioned = fn () => $this->finder(directory: $sources . '/Link');

            foreach ([$finder, $versioned] as $newFinder) {
                $this->cache->clear();
                $this->assertEqualsCanonicalizing(['Base', 'Child', 'Other'], $this->build($newFinder()));
                $this->assertEqualsCanonicalizing(['Base', 'Child', 'Other'], $this->build($newFinder()));
                $this->assertSame([], $this->mapped);

                $this->touch($this->path('Base'));
                $this->assertEqualsCanonicalizing(['Base', 'Child', 'Other'], $this->build($newFinder()));
                $this->assertEqualsCanonicalizing(['Base', 'Child'], $this->mapped);
            }
        } finally {
            $loader->unregister();
            unlink($sources . '/Link');
            rmdir($sources);
        }
    }

    public function testLinkMovedToAFileOfTheSameTime(): void
    {
        $sources = $this->directory . '-src';
        $link = $sources . '/Link';
        mkdir($sources . '/old', recursive: true);
        file_put_contents($sources . '/old/Other.php', '<?php');
        touch($sources . '/old/Other.php', filemtime($this->path('Other')));

        try {
            symlink($sources . '/old', $link);
            $this->assertSame([], $this->build($this->finder(['Other' => false], directory: $link)));

            unlink($link);
            symlink($this->directory, $link);
            $this->assertSame(['Other'], $this->build($this->finder(['Other' => true], 'v2', directory: $link)));

            unlink($link);
            symlink($sources . '/old', $link);
            $this->assertSame([], $this->build($this->finder(['Other' => false], 'v3', directory: $link)));
        } finally {
            unlink($link);
            unlink($sources . '/old/Other.php');
            rmdir($sources . '/old');
            rmdir($sources);
        }
    }

    /** An editor saves by writing a temporary file and renaming it over the original, which moves the directory's time. */
    public function testMapsOnlyTheFileThatWasReplaced(): void
    {
        $this->moveTimesBack();
        $keys = ['one', 'two', 'three'];
        $this->build($this->directoryFinder($this->cache), $keys);
        $this->assertCount(3, $this->iterations);

        file_put_contents($this->path('Other') . '~', file_get_contents($this->path('Other')));
        rename($this->path('Other') . '~', $this->path('Other'));

        $this->assertEqualsCanonicalizing(['Base', 'Child', 'Other'], $this->build($this->directoryFinder($this->cache), $keys));
        $this->assertSame(['Other', 'Other', 'Other'], $this->mapped);

        // One for the file that was replaced, where going through all the files takes one for each list.
        $this->assertCount(4, $this->iterations);
        $this->assertSame([$this->path('Other')], $this->iterations[3]);

        $this->build($this->directoryFinder($this->cache), $keys);
        $this->assertSame([], $this->mapped);
        $this->assertCount(4, $this->iterations);
    }

    public function testDirectoryTimeMovedWithTheSameFiles(): void
    {
        $this->moveTimesBack();
        $this->build($this->directoryFinder($this->cache), ['one', 'two']);
        $this->touch($this->directory);

        $this->build($this->directoryFinder($this->cache), ['one', 'two']);
        $this->assertSame([], $this->mapped);
        $this->assertCount(2, $this->iterations);
    }

    public function testFileMissingWhileIteratingComesBack(): void
    {
        $this->moveTimesBack();
        $this->build($this->directoryFinder($this->cache));

        // Goes missing after the list of files was checked, the way it does while a branch is switched.
        $finder = $this->directoryFinder($this->cache);
        $this->assertNotNull($finder->filesVersion());
        rename($this->path('Other'), $this->directory . '-Other');
        $this->assertEqualsCanonicalizing(['Base', 'Child'], $this->build($finder, ['another']));

        rename($this->directory . '-Other', $this->path('Other'));
        $this->assertEqualsCanonicalizing(['Base', 'Child', 'Other'], $this->build($this->directoryFinder($this->cache), ['another']));
    }

    public function testUnreadableFileIsSkippedWithoutIterating(): void
    {
        $this->makeUnreadable('Other');
        $this->moveTimesBack();
        $keys = ['one', 'two'];
        $this->assertEqualsCanonicalizing(['Base', 'Child'], $this->build($this->directoryFinder($this->cache), $keys));
        $this->assertCount(2, $this->iterations);

        $this->assertEqualsCanonicalizing(['Base', 'Child'], $this->build($this->directoryFinder($this->cache), $keys));
        $this->assertCount(2, $this->iterations);

        chmod($this->path('Other'), 0644);
        $this->assertEqualsCanonicalizing(['Base', 'Child', 'Other'], $this->build($this->directoryFinder($this->cache), $keys));
        $this->assertSame(['Other', 'Other'], $this->mapped);
    }

    public function testListedFileThatBecomesUnreadableSettles(): void
    {
        $this->moveTimesBack();
        $keys = ['one', 'two'];
        $this->build($this->directoryFinder($this->cache), $keys);
        $this->makeUnreadable('Other');
        $this->touch($this->path('Child'));

        // The edit has the finder iterated, which tells that the list is wrong. The next build makes a new one.
        $this->build($this->directoryFinder($this->cache), $keys);
        $this->assertEqualsCanonicalizing(['Base', 'Child'], $this->build($this->directoryFinder($this->cache), $keys));
        $iterations = $this->iterations->count();

        $this->assertEqualsCanonicalizing(['Base', 'Child'], $this->build($this->directoryFinder($this->cache), $keys));
        $this->assertSame([], $this->mapped);
        $this->assertCount($iterations, $this->iterations);
    }

    /** Each write to the cache moves the time of a scanned directory, and the first ones add files to it. */
    public function testCacheInsideTheScannedDirectorySettles(): void
    {
        $keys = ['one', 'two'];
        $build = function () use ($keys): array {
            $this->moveTimesBack();
            $this->cache = new Psr16Cache(new FilesystemAdapter(directory: $this->directory . '/cache'));

            return $this->build($this->directoryFinder($this->cache), $keys);
        };
        $storedLists = fn (): array => array_map(fn (string $key) => $this->cache->get($key . '.hash.versionedEntries'), $keys);

        // The first build adds the lists to the cache. The second one adds the list of files, which the first couldn't
        // store as the cache had just made its directory. The third one is the last to find a new file.
        for ($i = 0; $i < 3; $i++) {
            $build();
        }

        $this->assertCount(6, $this->iterations);
        $settledLists = $storedLists();

        for ($i = 0; $i < 3; $i++) {
            $this->assertEqualsCanonicalizing(['Base', 'Child', 'Other'], $build());
            $this->assertSame([], $this->mapped);
            $this->assertCount(6, $this->iterations);
            $this->assertEquals($settledLists, $storedLists());
        }
    }

    /**
     * Computes the lists the way one schema build does, and returns the last one.
     *
     * @param list<string> $keys
     *
     * @return list<string>
     */
    private function build(ClassFinder $finder, array $keys = ['key']): array
    {
        $this->mapped = [];
        $computedCache = $this->computedCache();
        $result = [];

        foreach ($keys as $key) {
            $result = $computedCache->compute(
                $finder,
                $key,
                fn (ReflectionClass $class) => $this->mapped[] = $class->getShortName(),
                static fn (array $entries) => array_values($entries),
            );
        }

        return $result;
    }

    private function computedCache(): SnapshotClassFinderComputedCache
    {
        return new SnapshotClassFinderComputedCache($this->cache, new ModificationTimes());
    }

    /** @param array<string, bool> $files Whether each file declares a class */
    private function finder(
        array $files = self::FILES,
        string|null $version = 'v1',
        bool $knowsVersionBeforeIteration = true,
        string|null $directory = null,
        string|null $versionOnceIterated = null,
    ): VersionedClassFinder
    {
        $classes = [];
        foreach (array_keys(self::FILES) as $name) {
            if (! isset($files[$name])) {
                continue;
            }

            $classes[($directory ?? $this->directory) . '/' . $name . '.php'] = $files[$name] ? $this->namespace . '\\' . $name : null;
        }

        return new class ($classes, $version, $versionOnceIterated ?? $version, $knowsVersionBeforeIteration, $this->iterations) implements VersionedClassFinder {
            /** @var callable(string): bool */
            private mixed $pathFilter;

            /** @var ArrayObject<string, string|null> Shared with the filtered clones */
            private ArrayObject $state;

            /**
             * @param array<string, class-string|null> $classes
             * @param ArrayObject<int, list<string>>   $iterations
             */
            public function __construct(
                private readonly array $classes,
                string|null $version,
                private readonly string|null $versionOnceIterated,
                bool $knowsVersion,
                private readonly ArrayObject $iterations,
            ) {
                $this->pathFilter = static fn () => true;
                $this->state = new ArrayObject(['version' => $knowsVersion ? $version : null]);
            }

            public function withPathFilter(callable $filter): ClassFinder
            {
                $that = clone $this;
                $that->pathFilter = $filter;

                return $that;
            }

            /** @return Traversable<class-string, ReflectionClass<object>> */
            public function getIterator(): Traversable
            {
                $iteration = $this->iterations->count();
                $this->iterations[$iteration] = [];

                foreach ($this->classes as $path => $class) {
                    if (! ($this->pathFilter)($path)) {
                        continue;
                    }

                    $this->iterations[$iteration] = [...$this->iterations[$iteration], $path];

                    if ($class === null) {
                        continue;
                    }

                    yield $class => new ReflectionClass($class);
                }

                $this->state['version'] = $this->versionOnceIterated;
            }

            public function hash(): string
            {
                return 'hash';
            }

            public function filesVersion(): string|null
            {
                return $this->state['version'];
            }
        };
    }

    /** A finder of the classes of the test that looks for the files in their directory. */
    private function directoryFinder(CacheInterface $cache): VersionedClassFinder
    {
        $loader = new ClassLoader();
        $loader->addPsr4($this->namespace . '\\', $this->directory);
        $fileFinder = new SnapshotFileFinder($cache, 'hash', new ModificationTimes(), $loader);
        $finder = new KcsClassFinder(
            (new ComposerFinder($loader))->withFileFinder($fileFinder)->inNamespace($this->namespace),
            'hash',
            $fileFinder,
        );

        return new class ($finder, $finder, $this->iterations) implements VersionedClassFinder {
            /** @param ArrayObject<int, list<string>> $iterations */
            public function __construct(
                private readonly KcsClassFinder $finder,
                private ClassFinder $filteredFinder,
                private readonly ArrayObject $iterations,
            ) {
            }

            public function withPathFilter(callable $filter): ClassFinder
            {
                $that = clone $this;
                $that->filteredFinder = $this->finder->withPathFilter(function (string $path) use ($filter): bool {
                    if (! $filter($path)) {
                        return false;
                    }

                    $iteration = $this->iterations->count() - 1;
                    $this->iterations[$iteration] = [...$this->iterations[$iteration], $path];

                    return true;
                });

                return $that;
            }

            /** @return Traversable<class-string, ReflectionClass<object>> */
            public function getIterator(): Traversable
            {
                $this->iterations[] = [];

                yield from $this->filteredFinder;
            }

            public function hash(): string
            {
                return $this->finder->hash();
            }

            public function filesVersion(): string|null
            {
                return $this->finder->filesVersion();
            }
        };
    }

    /** Makes what was just written look old enough for its time to be trusted, a new time for each call. */
    private function moveTimesBack(): void
    {
        clearstatcache();
        $time = time() - 1000 + $this->timesMovedBack++;

        foreach ([...array_keys(iterator_to_array($this->paths())), $this->directory] as $path) {
            if (filemtime($path) < time() - 100) {
                continue;
            }

            touch($path, $time);
        }

        clearstatcache();
    }

    /** @return RecursiveIteratorIterator<RecursiveDirectoryIterator> */
    private function paths(): RecursiveIteratorIterator
    {
        return new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($this->directory, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST,
        );
    }

    private function path(string $name): string
    {
        return $this->directory . '/' . $name . '.php';
    }

    private function write(string $name, string $code): void
    {
        file_put_contents($this->path($name), '<?php namespace ' . $this->namespace . '; ' . $code);
        require_once $this->path($name);
    }

    private function makeUnreadable(string $name): void
    {
        chmod($this->path($name), 0);
        clearstatcache();

        if (is_readable($this->path($name))) {
            $this->markTestSkipped('This user can read any file.');
        }
    }

    private function touch(string $fileName): void
    {
        touch($fileName, filemtime($fileName) + 1);
        clearstatcache();
    }
}

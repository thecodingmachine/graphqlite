<?php

declare(strict_types=1);

namespace TheCodingMachine\GraphQLite\Tests\Discovery;

use Closure;
use Composer\Autoload\ClassLoader;
use FilesystemIterator;
use Kcs\ClassFinder\FileFinder\DefaultFileFinder;
use Kcs\ClassFinder\Finder\ComposerFinder;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RuntimeException;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Cache\Psr16Cache;
use TheCodingMachine\GraphQLite\Cache\ModificationTimes;
use TheCodingMachine\GraphQLite\Discovery\KcsClassFinder;
use TheCodingMachine\GraphQLite\Discovery\SnapshotFileFinder;
use TheCodingMachine\GraphQLite\Discovery\SnapshotFileInfo;

use function array_diff;
use function array_filter;
use function array_keys;
use function array_map;
use function array_values;
use function clearstatcache;
use function escapeshellarg;
use function exec;
use function file_exists;
use function implode;
use function is_dir;
use function is_readable;
use function iterator_to_array;
use function preg_grep;
use function Safe\chmod;
use function Safe\file_put_contents;
use function Safe\filemtime;
use function Safe\mkdir;
use function Safe\realpath;
use function Safe\rename;
use function Safe\rmdir;
use function Safe\symlink;
use function Safe\touch;
use function Safe\unlink;
use function sort;
use function stat;
use function strlen;
use function substr;
use function sys_get_temp_dir;
use function time;
use function uniqid;

#[CoversClass(SnapshotFileFinder::class)]
#[CoversClass(SnapshotFileInfo::class)]
#[CoversClass(KcsClassFinder::class)]
class SnapshotFileFinderTest extends TestCase
{
    use ForgetsRegisteredLoaders;

    private string $directory;
    private ClassLoader $loader;
    private Psr16Cache $cache;
    private int $secondsPassed = 0;

    protected function setUp(): void
    {
        $this->directory = realpath(sys_get_temp_dir()) . '/' . uniqid('graphqlite', true);
        $this->cache = new Psr16Cache(new ArrayAdapter());

        mkdir($this->directory . '/src/Types/Empty', recursive: true);
        mkdir($this->directory . '/linked');
        mkdir($this->directory . '/vendor/composer', recursive: true);
        file_put_contents($this->directory . '/src/Root.php', '<?php');
        file_put_contents($this->directory . '/src/Types/A.php', '<?php');
        file_put_contents($this->directory . '/src/Types/B.php', '<?php');
        file_put_contents($this->directory . '/src/Types/.Hidden.php', '<?php');
        file_put_contents($this->directory . '/linked/Linked.php', '<?php');
        file_put_contents($this->directory . '/vendor/composer/autoload_psr4.php', '<?php return [];');
        symlink($this->directory . '/linked', $this->directory . '/src/Link');

        $this->loader = new ClassLoader($this->directory . '/vendor');
        $this->loader->addPsr4('SnapshotFileFinderTest\\', $this->directory . '/src');
        $this->loader->register();

        $this->letTimePass();
    }

    protected function tearDown(): void
    {
        $this->loader->unregister();
        $this->remove($this->directory);
    }

    public function testFindsTheSamePhpFilesAsTheDefaultFinder(): void
    {
        file_put_contents($this->directory . '/src/Types/README.md', '');
        mkdir($this->directory . '/src/Types/With.Dot');
        file_put_contents($this->directory . '/src/Types/With.Dot/C.PHP', '<?php');
        symlink($this->directory . '/linked/Linked.php', $this->directory . '/src/Types/LinkedFile.php');
        symlink($this->directory . '/missing', $this->directory . '/src/Types/Missing.php');
        $pattern = $this->directory . '/src/*';
        $finder = new SnapshotFileFinder($this->cache, 'hash', new ModificationTimes(), $this->loader);
        $expected = preg_grep('/\.php$/i', array_keys(iterator_to_array((new DefaultFileFinder())->search($pattern))));

        self::assertCount(6, $expected);
        self::assertEqualsCanonicalizing($expected, array_keys(iterator_to_array($finder->search($pattern))));
    }

    public function testReadsEachDirectoryOncePerBuild(): void
    {
        $directories = ['/src', '/src/Link', '/src/Types', '/src/Types/Empty'];
        $before = $this->request();
        $finder = $this->finder();

        self::assertNotNull($before[0]);
        self::assertSame(['/src/Link/Linked.php', '/src/Root.php', '/src/Types/A.php', '/src/Types/B.php'], $before[1]);

        FilesystemSpy::during(static fn () => [$finder->filesVersion(), $finder->filesVersion()]);

        self::assertSame($directories, $this->readDirectories());
        self::assertSame([$this->directory . '/vendor/composer/autoload_psr4.php'], $this->existing(FilesystemSpy::$statPaths));

        self::assertSame($before, FilesystemSpy::during(fn () => [$finder->filesVersion(), $this->files($finder)]));
        self::assertSame([], $this->readDirectories());

        // The names that were compared are also the ones the new list is made from.
        file_put_contents($this->directory . '/src/Types/C.php', '<?php');
        $finder = $this->finder();
        FilesystemSpy::during(fn () => [$finder->filesVersion(), $this->files($finder), $finder->filesVersion()]);

        self::assertSame($directories, $this->readDirectories());
    }

    public function testOrderOfTheNamesIsNotAChange(): void
    {
        $before = $this->request();

        FilesystemSpy::$reversesNames = true;
        self::assertSame($before[0], FilesystemSpy::during(fn () => $this->finder()->filesVersion()));

        $this->cache->clear();

        FilesystemSpy::$reversesNames = true;
        self::assertSame($before, FilesystemSpy::during(fn () => $this->request()));
    }

    /** A shared filesystem may do so for a moment, while the directory already lists the right names. */
    public function testDeletedFileThatIsStillSaidToExist(): void
    {
        [, $files] = $this->request();
        $path = $this->directory . '/src/Types/A.php';
        $stat = stat($path);
        rename($path, $this->directory . '/src/Types/C.php');

        FilesystemSpy::$staleStats = [$path => $stat];
        [$version, $filesAfter] = FilesystemSpy::during(fn () => $this->request());

        self::assertNotNull($version);
        self::assertSame(['/src/Link/Linked.php', '/src/Root.php', '/src/Types/B.php', '/src/Types/C.php'], $filesAfter);
        self::assertNotSame($files, $filesAfter);
        self::assertSame($version, $this->finder()->filesVersion());
    }

    /** @param Closure(string): mixed $change */
    #[DataProvider('changesThatLeaveThePhpFilesAlone')]
    public function testChangeThatLeavesThePhpFilesAlone(Closure $change): void
    {
        $before = $this->request();
        $change($this->directory . '/src/Types');

        // Known without iterating the finder.
        self::assertNotNull($before[0]);
        self::assertSame($before[0], $this->finder()->filesVersion());
        self::assertSame($before, $this->request());
    }

    /** @return iterable<string, array{Closure(string): mixed}> */
    public static function changesThatLeaveThePhpFilesAlone(): iterable
    {
        yield 'text file' => [static fn (string $directory) => file_put_contents($directory . '/README.md', '')];
        yield 'file without an extension' => [static fn (string $directory) => file_put_contents($directory . '/LICENSE', '')];
        yield 'temporary file of an editor' => [static fn (string $directory) => file_put_contents($directory . '/A.php~', '')];
        yield 'hidden file' => [static fn (string $directory) => file_put_contents($directory . '/.C.php', '<?php')];
        yield 'empty directory' => [static fn (string $directory) => mkdir($directory . '/New')];
        yield 'link to a text file' => [
            static function (string $directory): void {
                file_put_contents($directory . '/../../README.md', '');
                symlink($directory . '/../../README.md', $directory . '/README.md');
            },
        ];
        yield 'dangling link' => [static fn (string $directory) => symlink($directory . '/missing', $directory . '/C.php')];
    }

    /** Written before the names of the directories were stored. */
    public function testIgnoresAListWithDirectoryTimes(): void
    {
        $this->cache->set('classFinderFiles.hash', [
            'version' => 'old',
            'loaders' => 'old',
            'mapTimes' => [],
            'directoryTimes' => [$this->directory . '/src' => filemtime($this->directory . '/src')],
            'realPaths' => [],
            'files' => [$this->directory . '/src/*' => [$this->directory . '/src/Root.php']],
            'unreadableFiles' => [],
        ]);

        self::assertNull($this->finder()->filesVersion());

        [$version, $files] = $this->request();

        self::assertNotContains($version, [null, 'old']);
        self::assertSame(['/src/Link/Linked.php', '/src/Root.php', '/src/Types/A.php', '/src/Types/B.php'], $files);
    }

    public function testInPlaceEditChangesNeitherVersionNorFiles(): void
    {
        $before = $this->request();

        file_put_contents($this->directory . '/src/Types/A.php', '<?php // edited');
        touch($this->directory . '/src/Types/A.php', time() + 10);

        self::assertSame($before, $this->request());
    }

    /** An editor saves by writing a temporary file and renaming it over the original. */
    public function testFileReplacedByOneOfTheSameName(): void
    {
        $before = $this->request();
        self::assertNotNull($before[0]);

        file_put_contents($this->directory . '/src/Types/A.php~', '<?php // edited');
        rename($this->directory . '/src/Types/A.php~', $this->directory . '/src/Types/A.php');

        // Known without iterating the finder.
        self::assertSame($before[0], $this->finder()->filesVersion());
        self::assertSame($before, $this->request());
    }

    public function testFileDeletedAndWrittenAgain(): void
    {
        $before = $this->request();

        unlink($this->directory . '/src/Types/A.php');
        file_put_contents($this->directory . '/src/Types/A.php', '<?php // edited');

        self::assertSame($before, $this->request());
    }

    public function testListedFileIsMissingWhileIterating(): void
    {
        $before = $this->request();
        $finder = $this->finder();

        self::assertSame($before[0], $finder->filesVersion());

        rename($this->directory . '/src/Types/A.php', $this->directory . '/A.php');

        self::assertNotContains('/src/Types/A.php', $this->files($finder));
        self::assertNull($finder->filesVersion());

        rename($this->directory . '/A.php', $this->directory . '/src/Types/A.php');

        self::assertSame($before, $this->request());
    }

    public function testAddedFile(): void
    {
        $this->assertChange(
            fn () => file_put_contents($this->directory . '/src/Types/C.php', '<?php'),
            added: ['/src/Types/C.php'],
        );
    }

    public function testFileAddedToSearchedRoot(): void
    {
        $this->assertChange(
            fn () => file_put_contents($this->directory . '/src/Other.php', '<?php'),
            added: ['/src/Other.php'],
        );
    }

    public function testDeletedFile(): void
    {
        $this->assertChange(
            fn () => unlink($this->directory . '/src/Types/A.php'),
            removed: ['/src/Types/A.php'],
        );
    }

    public function testRenamedFile(): void
    {
        $this->assertChange(
            fn () => rename($this->directory . '/src/Types/A.php', $this->directory . '/src/Types/C.php'),
            added: ['/src/Types/C.php'],
            removed: ['/src/Types/A.php'],
        );
    }

    public function testNewSubdirectory(): void
    {
        $this->assertChange(
            function (): void {
                mkdir($this->directory . '/src/Types/New');
                file_put_contents($this->directory . '/src/Types/New/C.php', '<?php');
            },
            added: ['/src/Types/New/C.php'],
        );
    }

    public function testFileAddedTwoLevelsDown(): void
    {
        $this->assertChange(
            fn () => file_put_contents($this->directory . '/src/Types/Empty/C.php', '<?php'),
            added: ['/src/Types/Empty/C.php'],
        );
    }

    public function testRemovedSubdirectory(): void
    {
        mkdir($this->directory . '/src/Types/Empty/Deeper');
        file_put_contents($this->directory . '/src/Types/Empty/Deeper/C.php', '<?php');

        $this->assertChange(
            fn () => $this->remove($this->directory . '/src/Types'),
            removed: ['/src/Types/A.php', '/src/Types/B.php', '/src/Types/Empty/Deeper/C.php'],
        );
    }

    public function testRenamedSubdirectory(): void
    {
        $this->assertChange(
            fn () => rename($this->directory . '/src/Types', $this->directory . '/src/Models'),
            added: ['/src/Models/A.php', '/src/Models/B.php'],
            removed: ['/src/Types/A.php', '/src/Types/B.php'],
        );
    }

    public function testFileReplacedByADirectoryOfTheSameNameAndBack(): void
    {
        $path = $this->directory . '/src/Types/Later';
        file_put_contents($path, '');

        $this->assertChange(
            static function () use ($path): void {
                unlink($path);
                mkdir($path);
                file_put_contents($path . '/C.php', '<?php');
            },
            added: ['/src/Types/Later/C.php'],
        );
        $this->assertChange(
            function () use ($path): void {
                $this->remove($path);
                file_put_contents($path, '');
            },
            removed: ['/src/Types/Later/C.php'],
        );
    }

    public function testUnreadableDirectory(): void
    {
        $directory = $this->directory . '/src/Types';
        $before = $this->request();
        $this->makeUnreadable($directory);

        try {
            [$version, $files] = $this->request();

            self::assertNotContains($version, [null, $before[0]]);
            self::assertSame(['/src/Link/Linked.php', '/src/Root.php'], $files);
            self::assertSame($version, $this->finder()->filesVersion());
        } finally {
            chmod($directory, 0755);
        }

        self::assertSame($before, $this->request());
    }

    public function testFileAddedToLinkedDirectory(): void
    {
        $this->assertChange(
            fn () => file_put_contents($this->directory . '/linked/C.php', '<?php'),
            added: ['/src/Link/C.php'],
        );
    }

    public function testSubdirectoryAddedToLinkedDirectory(): void
    {
        $this->assertChange(
            function (): void {
                mkdir($this->directory . '/linked/New');
                file_put_contents($this->directory . '/linked/New/C.php', '<?php');
            },
            added: ['/src/Link/New/C.php'],
        );
    }

    public function testTargetOfDanglingLinkAppears(): void
    {
        symlink($this->directory . '/later', $this->directory . '/src/Types/Later');

        $this->assertChange(
            function (): void {
                mkdir($this->directory . '/later');
                file_put_contents($this->directory . '/later/C.php', '<?php');
            },
            added: ['/src/Types/Later/C.php'],
        );
    }

    public function testTargetOfLinkedFileGoesAndComesBack(): void
    {
        file_put_contents($this->directory . '/linked/Target.php', '<?php');
        symlink($this->directory . '/linked/Target.php', $this->directory . '/src/Types/LinkedFile.php');
        rename($this->directory . '/src/Link', $this->directory . '/unused');

        $this->assertChange(
            fn () => unlink($this->directory . '/linked/Target.php'),
            removed: ['/src/Types/LinkedFile.php'],
        );
        $this->assertChange(
            fn () => file_put_contents($this->directory . '/linked/Target.php', '<?php'),
            added: ['/src/Types/LinkedFile.php'],
        );
    }

    /** The searched directory, or one inside it, is reached through a link that is pointed at another directory. */
    #[TestWith(['/src/Types/Release'])]
    #[TestWith(['/src/Release'])]
    #[TestWith(['/src'])]
    public function testLinkLedToAnotherDirectory(string $link): void
    {
        foreach (['One', 'Two'] as $name) {
            mkdir($this->directory . '/releases/' . $name, recursive: true);
            file_put_contents($this->directory . '/releases/' . $name . '/' . $name . '.php', '<?php');
        }

        if ($link === '/src') {
            rename($this->directory . '/src', $this->directory . '/unused');
        }

        symlink($this->directory . '/releases/One', $this->directory . '/current');
        symlink($this->directory . '/current', $this->directory . $link);

        $this->assertChange(
            // Another process does it, as PHP forgets where a link leads when it deletes one itself.
            fn () => $this->execute('ln', '-sfn', $this->directory . '/releases/Two', $this->directory . '/current'),
            added: [$link . '/Two.php'],
            removed: [$link . '/One.php'],
        );
    }

    public function testLinkLedToAnotherDirectoryWithTheSameFiles(): void
    {
        foreach (['One', 'Two'] as $name) {
            mkdir($this->directory . '/releases/' . $name, recursive: true);
            file_put_contents($this->directory . '/releases/' . $name . '/C.php', '<?php');
        }

        symlink($this->directory . '/releases/One', $this->directory . '/current');
        symlink($this->directory . '/current', $this->directory . '/src/Types/Release');

        $this->assertChange(
            fn () => $this->execute('ln', '-sfn', $this->directory . '/releases/Two', $this->directory . '/current'),
        );
    }

    public function testUnreadableFileBecomesReadable(): void
    {
        $file = $this->directory . '/src/Types/A.php';
        $this->makeUnreadable($file);

        [$version, $files] = $this->request();

        self::assertNotNull($version);
        self::assertNotContains('/src/Types/A.php', $files);

        // The list is stored all the same.
        self::assertSame($version, $this->finder()->filesVersion());
        self::assertSame([$version, $files], $this->request());

        $this->assertChange(static fn () => chmod($file, 0644), added: ['/src/Types/A.php']);
    }

    public function testUnreadableFileAdded(): void
    {
        [$version, $files] = $this->request();

        file_put_contents($this->directory . '/src/Types/C.php', '<?php');
        $this->makeUnreadable($this->directory . '/src/Types/C.php');

        // Known to be unreadable before the finder is iterated, so its version stays the same once it has been.
        $finder = $this->finder();
        $versionWithFile = $finder->filesVersion();

        self::assertNotNull($versionWithFile);
        self::assertNotSame($version, $versionWithFile);
        self::assertSame($files, $this->files($finder));
        self::assertSame($versionWithFile, $finder->filesVersion());

        chmod($this->directory . '/src/Types/C.php', 0644);

        self::assertNotContains($this->finder()->filesVersion(), [null, $version, $versionWithFile]);
        self::assertSame([...$files, '/src/Types/C.php'], $this->request()[1]);
    }

    /** Making a file unreadable changes no name, so it takes an iteration to notice. */
    public function testListedFileBecomesUnreadable(): void
    {
        [$version, $files] = $this->request();
        $this->makeUnreadable($this->directory . '/src/Types/A.php');

        self::assertSame($version, $this->finder()->filesVersion());

        $withoutFile = array_values(array_diff($files, ['/src/Types/A.php']));

        self::assertSame([null, $withoutFile], $this->request());

        // From here on the list is known to have an unreadable file.
        $settled = $this->request();

        self::assertNotContains($settled[0], [null, $version]);
        self::assertSame($withoutFile, $settled[1]);
        self::assertSame($settled[0], $this->finder()->filesVersion());
        self::assertSame($settled, $this->request());

        chmod($this->directory . '/src/Types/A.php', 0644);

        self::assertSame([$version, $files], $this->request());
    }

    public function testUnreadableFileBecomesReadableWhileIterating(): void
    {
        $file = $this->directory . '/src/Types/A.php';
        $this->makeUnreadable($file);
        $this->request();
        $finder = $this->finder();

        self::assertNotNull($finder->filesVersion());

        chmod($file, 0644);

        self::assertContains('/src/Types/A.php', $this->files($finder));
        self::assertNull($finder->filesVersion());
    }

    /** The class finder already asks whether it can read each file, every time it is iterated. */
    public function testLooksAtAFileOnlyWhenAsked(): void
    {
        $this->request();
        $finder = new SnapshotFileFinder($this->cache, 'hash', new ModificationTimes(), $this->loader);
        $version = $finder->version();

        self::assertNotNull($version);

        unlink($this->directory . '/src/Types/A.php');
        $files = iterator_to_array($finder->search($this->directory . '/src/*'));

        self::assertSame($version, $finder->version());
        self::assertTrue($files[$this->directory . '/src/Types/B.php']->isReadable());
        self::assertSame($version, $finder->version());
        self::assertFalse($files[$this->directory . '/src/Types/A.php']->isReadable());
        self::assertNull($finder->version());
    }

    public function testUnreadableFileThatIsNotPhp(): void
    {
        file_put_contents($this->directory . '/src/Types/secret.txt', '');
        chmod($this->directory . '/src/Types/secret.txt', 0);

        self::assertNotNull($this->request()[0]);
    }

    public function testLoaderWithoutVendorDirectory(): void
    {
        $this->loader->unregister();
        $this->loader = new ClassLoader();
        $this->loader->addPsr4('SnapshotFileFinderTest\\', $this->directory . '/src');
        mkdir($this->directory . '/other');
        file_put_contents($this->directory . '/other/C.php', '<?php');
        file_put_contents($this->directory . '/other/D.php', '<?php');

        $this->assertChange(
            fn () => $this->loader->addPsr4('SnapshotFileFinderTest\\Other\\', $this->directory . '/other'),
            added: ['/other/C.php', '/other/D.php'],
        );

        [$version] = $this->request();
        $this->loader->addClassMap(['SnapshotFileFinderTest\\Mapped' => $this->directory . '/other/C.php']);

        self::assertNotSame($version, $this->finder()->filesVersion());
    }

    public function testAutoloadMapTouched(): void
    {
        $this->assertChange(fn () => touch($this->directory . '/vendor/composer/autoload_psr4.php'));
    }

    public function testDirectoryAddedByDumpAutoload(): void
    {
        mkdir($this->directory . '/other');
        file_put_contents($this->directory . '/other/C.php', '<?php');

        $this->assertChange(
            function (): void {
                file_put_contents($this->directory . '/vendor/composer/autoload_psr4.php', '<?php return []; // dumped');
                $this->loader->addPsr4('SnapshotFileFinderTest\\Other\\', $this->directory . '/other');
            },
            added: ['/other/C.php'],
        );
    }

    public function testDirectoryAddedToLoaderAtRunTime(): void
    {
        mkdir($this->directory . '/other');
        file_put_contents($this->directory . '/other/C.php', '<?php');

        $this->assertChange(
            fn () => $this->loader->addPsr4('SnapshotFileFinderTest\\Other\\', $this->directory . '/other'),
            added: ['/other/C.php'],
        );
    }

    public function testAutoloadMapWrittenInTheSecondOfTheRequest(): void
    {
        // A time ahead of the clock stands for the second of the request, which the test could otherwise outlive.
        touch($this->directory . '/vendor/composer/autoload_psr4.php', time() + 60);

        self::assertNull($this->request()[0]);
        self::assertNull($this->finder()->filesVersion());
    }

    /** The clock of a mounted filesystem may run behind, and some filesystems only keep even seconds. */
    #[TestWith([0])]
    #[TestWith([1])]
    #[TestWith([2])]
    public function testAutoloadMapWrittenJustBeforeTheRequest(int $secondsBefore): void
    {
        do {
            $time = time();
            touch($this->directory . '/vendor/composer/autoload_psr4.php', $time - $secondsBefore);
            [$version] = $this->request();
        } while ($time !== time());

        self::assertNull($version);
    }

    public function testVersionIsUnknownUntilIteratedToTheEnd(): void
    {
        $finder = $this->finder();

        self::assertNull($finder->filesVersion());

        // Stops at the first file.
        $filtered = $finder->withPathFilter(static fn () => throw new RuntimeException('stop'));

        try {
            iterator_to_array($filtered);
            self::fail('The path filter should have been called.');
        } catch (RuntimeException) {
        }

        self::assertNull($finder->filesVersion());
        self::assertNull($this->finder()->filesVersion());
    }

    public function testFilteredFindersShareOneList(): void
    {
        $finder = $this->finder();
        $files = $this->files($finder);

        file_put_contents($this->directory . '/src/Types/C.php', '<?php');

        self::assertSame($files, $this->files($finder));
        self::assertNotSame($files, $this->files($this->finder()));
    }

    public function testRequestsMakingTheListAtOnceAgreeOnVersion(): void
    {
        [$version] = $this->request();
        $this->cache->clear();

        self::assertSame($version, $this->request()[0]);
    }

    /**
     * Checks that the change is seen by the next request, and that the version it leads to is a new one.
     *
     * The time of every directory is put back, as a filesystem shared with a container may go on reporting the old one.
     *
     * @param list<string> $added
     * @param list<string> $removed
     */
    private function assertChange(callable $change, array $added = [], array $removed = []): void
    {
        [$version, $files] = $this->request();

        self::assertNotNull($version);

        $times = $this->directoryTimes();
        $change();

        foreach ($times as $directory => $time) {
            if (! is_dir($directory)) {
                continue;
            }

            touch($directory, $time);
        }

        $expectedFiles = [...array_diff($files, $removed), ...$added];
        sort($expectedFiles);

        self::assertNotSame($version, $this->finder()->filesVersion());
        self::assertSame($expectedFiles, $this->request()[1]);

        $this->letTimePass();

        [$versionAfter, $filesAfter] = $this->request();

        self::assertNotNull($versionAfter);
        self::assertNotSame($version, $versionAfter);
        self::assertSame($expectedFiles, $filesAfter);
        self::assertSame([$versionAfter, $filesAfter], $this->request());
    }

    /** @return array{string|null, list<string>} */
    private function request(): array
    {
        $finder = $this->finder();
        $files = $this->files($finder);

        return [$finder->filesVersion(), $files];
    }

    private function finder(): KcsClassFinder
    {
        $fileFinder = new SnapshotFileFinder($this->cache, 'hash', new ModificationTimes(), $this->loader);

        return new KcsClassFinder(
            (new ComposerFinder($this->loader))->withFileFinder($fileFinder)->inNamespace('SnapshotFileFinderTest'),
            'hash',
            $fileFinder,
        );
    }

    /**
     * The files offered by the finder, relative to the temp directory. None of them is loaded.
     *
     * @return list<string>
     */
    private function files(KcsClassFinder $finder): array
    {
        $files = [];
        $filtered = $finder->withPathFilter(static function (string $path) use (&$files): bool {
            $files[] = $path;

            return false;
        });

        self::assertSame([], iterator_to_array($filtered));

        $files = array_map(fn (string $path) => substr($path, strlen($this->directory)), $files);
        sort($files);

        return $files;
    }

    /** @return array<string, int> */
    private function directoryTimes(): array
    {
        clearstatcache();
        $times = [$this->directory => filemtime($this->directory)];

        foreach ($this->paths($this->directory) as $path => $file) {
            if (! $file->isDir() || $file->isLink()) {
                continue;
            }

            $times[$path] = $file->getMTime();
        }

        return $times;
    }

    /** @return list<string> The directories read since the spy started, relative to the temp directory */
    private function readDirectories(): array
    {
        $directories = array_map(fn (string $path) => substr($path, strlen($this->directory)), FilesystemSpy::$readDirectories);
        sort($directories);

        return $directories;
    }

    /**
     * @param list<string> $paths
     *
     * @return list<string>
     */
    private function existing(array $paths): array
    {
        return array_values(array_filter($paths, file_exists(...)));
    }

    private function makeUnreadable(string $file): void
    {
        chmod($file, 0);
        clearstatcache();

        if (is_readable($file)) {
            self::markTestSkipped('This user can read any file.');
        }
    }

    private function execute(string ...$command): void
    {
        exec(implode(' ', array_map(escapeshellarg(...), $command)), $output, $exitCode);

        self::assertSame(0, $exitCode);
    }

    /** Makes an autoload map that was just written look old enough for its time to be trusted, a new time for each call. */
    private function letTimePass(): void
    {
        clearstatcache();
        $map = $this->directory . '/vendor/composer/autoload_psr4.php';

        if (filemtime($map) < time() - 100) {
            return;
        }

        touch($map, time() - 1000 + $this->secondsPassed++);
    }

    private function remove(string $directory): void
    {
        foreach ($this->paths($directory) as $path => $file) {
            $file->isDir() && ! $file->isLink() ? rmdir($path) : unlink($path);
        }

        rmdir($directory);
    }

    /** @return RecursiveIteratorIterator<RecursiveDirectoryIterator> */
    private function paths(string $directory): RecursiveIteratorIterator
    {
        return new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($directory, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST,
        );
    }
}

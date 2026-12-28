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
use UnexpectedValueException;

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
use function is_executable;
use function is_link;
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

    /** @var array<string, true> */
    private array $unreadableDirectories = [];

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
        array_map($this->makeReadable(...), array_keys($this->unreadableDirectories));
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
        file_put_contents($this->directory . '/src/Types/README.md', '');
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

    /**
     * @param string $directory The one that can't be read
     * @param string $searchedDirectory The path it is searched by
     */
    #[TestWith(['/src/Types', '/src/Types'])]
    #[TestWith(['/src/Types/Empty', '/src/Types/Empty'])]
    #[TestWith(['/linked', '/src/Link'])]
    public function testListedDirectoryBecomesUnreadable(string $directory, string $searchedDirectory): void
    {
        $before = $this->request();
        self::assertNotNull($before[0]);

        $this->makeUnreadable($this->directory . $directory);
        $this->assertFailsOn($searchedDirectory, fn () => $this->finder()->filesVersion());
        $this->assertFailsOn($searchedDirectory, fn () => $this->request());

        $this->makeReadable($this->directory . $directory);
        self::assertSame($before[0], $this->finder()->filesVersion());
        self::assertSame($before, $this->request());
    }

    #[TestWith(['/src/Types', '/src/Types'])]
    #[TestWith(['/linked', '/src/Link'])]
    public function testDirectoryIsUnreadableAtTheFirstBuild(string $directory, string $searchedDirectory): void
    {
        $this->makeUnreadable($this->directory . $directory);
        $this->assertFailsOn($searchedDirectory, fn () => $this->request());
        $this->assertFailsOn($searchedDirectory, fn () => $this->request());

        $this->makeReadable($this->directory . $directory);
        [$version, $files] = $this->request();

        self::assertNotNull($version);
        self::assertSame(['/src/Link/Linked.php', '/src/Root.php', '/src/Types/A.php', '/src/Types/B.php'], $files);
    }

    /** @param bool $isFileBefore Whether the directory takes the place of a file, which leaves the names as they were */
    #[TestWith([false])]
    #[TestWith([true])]
    public function testUnreadableDirectoryAdded(bool $isFileBefore): void
    {
        $directory = $this->directory . '/src/Types/New';

        if ($isFileBefore) {
            file_put_contents($directory, '');
        }

        [, $files] = $this->request();

        if ($isFileBefore) {
            unlink($directory);
        }

        mkdir($directory);
        file_put_contents($directory . '/C.php', '<?php');
        $this->makeUnreadable($directory);
        $this->assertFailsOn('/src/Types/New', fn () => $this->finder()->filesVersion());
        $this->assertFailsOn('/src/Types/New', fn () => $this->request());

        $this->makeReadable($directory);
        self::assertSame([...$files, '/src/Types/New/C.php'], $this->request()[1]);
    }

    /**
     * @param list<string> $searchedDirectories
     * @param string $directory The one that can't be read
     * @param string $namedDirectory The path the message names it by
     */
    #[TestWith([['/src'], '/src', '/src'])]
    #[TestWith([['/src/'], '/src', '/src'])]
    #[TestWith([['/src/Link'], '/linked', '/src/Link'])]
    #[TestWith([['/src/Types', '/src'], '/src/Types', '/src/Types'])]
    #[TestWith([['/src', '/src/Types/'], '/src/Types', '/src/Types'])]
    public function testUnreadableSearchedRoot(array $searchedDirectories, string $directory, string $namedDirectory): void
    {
        $this->loader->setPsr4('SnapshotFileFinderTest\\', array_map(fn (string $path) => $this->directory . $path, $searchedDirectories));
        $before = $this->request();
        self::assertNotNull($before[0]);

        $this->makeUnreadable($this->directory . $directory);

        for ($i = 0; $i < 2; $i++) {
            $this->assertFailsOn($namedDirectory, fn () => $this->finder()->filesVersion());
            $this->assertFailsOn($namedDirectory, fn () => $this->request());
        }

        $this->makeReadable($this->directory . $directory);
        self::assertSame($before[0], $this->finder()->filesVersion());
        self::assertSame($before, $this->request());

        $this->cache->clear();
        $this->makeUnreadable($this->directory . $directory);
        $this->assertFailsOn($namedDirectory, fn () => $this->request());
        $this->assertFailsOn($namedDirectory, fn () => $this->request());

        $this->makeReadable($this->directory . $directory);
        self::assertSame($before, $this->request());
    }

    /**
     * Composer goes on registering a directory that isn't there.
     *
     * @param Closure(string): mixed $create
     */
    #[DataProvider('searchedRootsWithoutFiles')]
    public function testSearchedRootThatIsNotADirectory(Closure $create): void
    {
        $root = $this->directory . '/optional';
        [, $files] = $this->request();
        $create($root);
        $this->loader->addPsr4('SnapshotFileFinderTest\\Optional\\', $root);

        [$version, $filesAfter] = $this->request();
        self::assertNotNull($version);
        self::assertSame($files, $filesAfter);
        self::assertSame($version, $this->finder()->filesVersion());

        if (file_exists($root) || is_link($root)) {
            unlink($root);
        }

        mkdir($root);
        file_put_contents($root . '/C.php', '<?php');
        $this->makeUnreadable($root);
        $this->assertFailsOn('/optional', fn () => $this->finder()->filesVersion());
        $this->assertFailsOn('/optional', fn () => $this->request());

        $this->makeReadable($root);
        self::assertSame(['/optional/C.php', ...$files], $this->request()[1]);
    }

    /** @return iterable<string, array{Closure(string): mixed}> */
    public static function searchedRootsWithoutFiles(): iterable
    {
        yield 'missing' => [static fn (string $root) => null];
        yield 'file' => [static fn (string $root) => file_put_contents($root, '')];
        yield 'unreadable file' => [
            static function (string $root): void {
                file_put_contents($root, '');
                chmod($root, 0);
            },
        ];
        yield 'dangling link' => [static fn (string $root) => symlink($root . '/missing', $root)];
    }

    public function testFileReplacedByUnreadableSearchedRootInsideAnotherOne(): void
    {
        $directory = $this->directory . '/src/Types/Later';
        $this->loader->setPsr4('SnapshotFileFinderTest\\', [$this->directory . '/src', $directory]);
        file_put_contents($directory, '');
        self::assertNotNull($this->request()[0]);

        unlink($directory);
        mkdir($directory);
        $this->makeUnreadable($directory);

        $this->assertFailsOn('/src/Types/Later', fn () => $this->finder()->filesVersion());
        $this->assertFailsOn('/src/Types/Later', fn () => $this->request());
    }

    /** @param string $searchedDirectory The one that can only be listed, or one that it is inside of */
    #[TestWith(['Empty', '/src'])]
    #[TestWith(['With.Dot', '/src'])]
    #[TestWith(['Empty', '/src/Types'])]
    #[TestWith(['With.Dot', '/src/Types'])]
    public function testUnreadableDirectoryInsideOneThatCanOnlyBeListed(string $name, string $searchedDirectory): void
    {
        $this->loader->setPsr4('SnapshotFileFinderTest\\', $this->directory . $searchedDirectory);
        $directory = $this->directory . '/src/Types';
        rename($directory . '/Empty', $directory . '/' . $name);
        $before = $this->request();
        $this->makeListable($directory);

        try {
            iterator_to_array((new DefaultFileFinder())->search($this->directory . '/src/*'));
            self::markTestSkipped('PHP takes the directory for a file on this system.');
        } catch (UnexpectedValueException) {
        }

        $this->assertFailsOn('/src/Types/' . $name, fn () => $this->finder()->filesVersion());
        $this->assertFailsOn('/src/Types/' . $name, fn () => $this->request());
        $this->cache->clear();
        $this->assertFailsOn('/src/Types/' . $name, fn () => $this->request());

        $this->makeReadable($directory);
        self::assertSame($before, $this->request());
    }

    /**
     * The default finder doesn't fail on it either, as it holds no directory that would be searched.
     *
     * @param string $searchedDirectory One that it is inside of, or that leads to it
     */
    #[TestWith(['/src'])]
    #[TestWith(['/src/Link'])]
    public function testDirectoryThatCanOnlyBeListed(string $searchedDirectory): void
    {
        $directory = '/linked';
        $this->loader->setPsr4('SnapshotFileFinderTest\\', $this->directory . $searchedDirectory);
        file_put_contents($this->directory . '/linked/LICENSE', '');
        mkdir($this->directory . '/linked/.hidden');
        $before = $this->request();
        $this->makeListable($this->directory . $directory);

        for ($i = 0; $i < 2; $i++) {
            iterator_to_array((new DefaultFileFinder())->search($this->directory . $searchedDirectory . '/*'));
            self::assertNotSame($before[0], $this->request()[0]);

            $this->cache->clear();
        }

        $this->makeReadable($this->directory . $directory);
        self::assertSame($before, $this->request());
    }

    /** The parts of a schema that are built later use the same finder. */
    public function testFinderIsUsedAgainAfterItFailed(): void
    {
        $before = $this->request();
        $this->makeUnreadable($this->directory . '/src/Types');
        $finder = $this->finder();
        $this->assertFailsOn('/src/Types', $finder->filesVersion(...));
        $this->assertFailsOn('/src/Types', fn () => $this->files($finder));

        $this->makeReadable($this->directory . '/src/Types');

        self::assertSame($before[1], $this->files($finder));
        self::assertSame($before[0], $finder->filesVersion());
        self::assertSame($before[0], $this->finder()->filesVersion());
    }

    /**
     * A shared filesystem may do so for a moment, while opening the directory already fails.
     *
     * @param list<string> $searchedDirectories
     */
    #[TestWith([['/src']])]
    #[TestWith([['/src/Types', '/src']])]
    public function testDeletedDirectoryThatIsStillSaidToExist(array $searchedDirectories): void
    {
        $this->loader->setPsr4('SnapshotFileFinderTest\\', array_map(fn (string $path) => $this->directory . $path, $searchedDirectories));
        $this->request();
        $path = $this->directory . '/src/Types';
        $stat = stat($path);
        $this->remove($path);

        // The first request goes by the stored names, the second one has none.
        for ($i = 0; $i < 2; $i++) {
            FilesystemSpy::$staleStats = [$path => $stat];
            FilesystemSpy::$staleNames = [$this->directory . '/src' => ['Types']];
            [$version, $files] = FilesystemSpy::during(fn () => $this->request());

            self::assertContains($path, FilesystemSpy::$readDirectories);
            self::assertNotNull($version);
            self::assertSame(['/src/Link/Linked.php', '/src/Root.php'], $files);

            $this->cache->clear();
        }

        self::assertSame([$version, $files], $this->request());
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

    /**
     * The class finder asks whether it can read each file, and is told without a second look. PHP remembers nothing
     * about a missing file, so asking whether a directory has taken its place looks again.
     */
    public function testLooksAtEachFileOnceAsItIsOffered(): void
    {
        $this->request();
        $finder = new SnapshotFileFinder($this->cache, 'hash', new ModificationTimes(), $this->loader);
        $version = $finder->version();

        self::assertNotNull($version);

        unlink($this->directory . '/src/Types/A.php');
        $offered = [];
        FilesystemSpy::during(function () use ($finder, &$offered): void {
            foreach ($finder->search($this->directory . '/src/*') as $path => $file) {
                $offered[$path] = [$file->isReadable(), $finder->version()];
            }
        });

        self::assertSame([
            $this->directory . '/src/Link/Linked.php' => [true, $version],
            $this->directory . '/src/Root.php' => [true, $version],
            $this->directory . '/src/Types/A.php' => [false, null],
            $this->directory . '/src/Types/B.php' => [true, null],
        ], $offered);
        self::assertSame([
            $this->directory . '/src/Link/Linked.php',
            $this->directory . '/src/Root.php',
            $this->directory . '/src/Types/A.php',
            $this->directory . '/src/Types/A.php',
            $this->directory . '/src/Types/B.php',
        ], FilesystemSpy::$statPaths);
    }

    /** A build goes through the finder once for each thing it looks for in the classes. */
    public function testLooksAtEachFileOncePerBuild(): void
    {
        $this->request();
        $finder = new SnapshotFileFinder($this->cache, 'hash', new ModificationTimes(), $this->loader);
        $finder->version();
        $search = fn (): array => array_map(
            static fn (SnapshotFileInfo $file): bool => $file->isReadable(),
            iterator_to_array($finder->search($this->directory . '/src/*')),
        );

        $readable = FilesystemSpy::during($search);

        self::assertCount(4, $readable);
        self::assertSame(array_keys($readable), FilesystemSpy::$statPaths);

        self::assertSame($readable, FilesystemSpy::during($search));
        self::assertSame([], FilesystemSpy::$statPaths);
    }

    /** A name without a dot could be the one of a directory. */
    #[TestWith(['secret.txt'])]
    #[TestWith(['LICENSE'])]
    public function testUnreadableFileThatIsNotPhp(string $name): void
    {
        $before = $this->request();
        file_put_contents($this->directory . '/src/Types/' . $name, '');
        $this->makeUnreadable($this->directory . '/src/Types/' . $name);

        self::assertNotNull($before[0]);
        self::assertSame($before[0], $this->finder()->filesVersion());
        self::assertSame($before, $this->request());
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

    /** @param callable(): mixed $build */
    private function assertFailsOn(string $directory, callable $build): void
    {
        try {
            $build();
        } catch (UnexpectedValueException $exception) {
            self::assertStringContainsString($this->directory . $directory . ')', $exception->getMessage());

            return;
        }

        self::fail('The directory cannot be read, so the build should have failed.');
    }

    private function makeUnreadable(string $path): void
    {
        if (is_dir($path)) {
            $this->unreadableDirectories[$path] = true;
        }

        chmod($path, 0);
        clearstatcache();

        if (is_readable($path)) {
            self::markTestSkipped('This user can read any file.');
        }
    }

    private function makeListable(string $directory): void
    {
        $this->unreadableDirectories[$directory] = true;
        chmod($directory, 0400);
        clearstatcache();

        if (is_executable($directory)) {
            self::markTestSkipped('This user can enter any directory.');
        }
    }

    private function makeReadable(string $directory): void
    {
        chmod($directory, 0755);
        unset($this->unreadableDirectories[$directory]);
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

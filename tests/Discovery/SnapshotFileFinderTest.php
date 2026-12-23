<?php

declare(strict_types=1);

namespace TheCodingMachine\GraphQLite\Tests\Discovery;

use Composer\Autoload\ClassLoader;
use FilesystemIterator;
use Kcs\ClassFinder\FileFinder\DefaultFileFinder;
use Kcs\ClassFinder\Finder\ComposerFinder;
use PHPUnit\Framework\Attributes\CoversClass;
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
use function array_keys;
use function array_map;
use function array_values;
use function clearstatcache;
use function escapeshellarg;
use function exec;
use function implode;
use function is_readable;
use function iterator_to_array;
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

    public function testFindsTheSameFilesAsTheDefaultFinder(): void
    {
        $pattern = $this->directory . '/src/*';
        $finder = new SnapshotFileFinder($this->cache, 'hash', new ModificationTimes(), $this->loader);

        self::assertSame(
            array_keys(iterator_to_array((new DefaultFileFinder())->search($pattern))),
            array_keys(iterator_to_array($finder->search($pattern))),
        );
    }

    public function testKeepsVersionAndDoesNotWalkWhileNoTimeHasMoved(): void
    {
        [$version, $files] = $this->request();

        self::assertNotNull($version);
        self::assertSame(['/src/Link/Linked.php', '/src/Root.php', '/src/Types/A.php', '/src/Types/B.php'], $files);

        // Only a walk could find this file, as the time of its directory is put back.
        $time = filemtime($this->directory . '/src/Types');
        file_put_contents($this->directory . '/src/Types/C.php', '<?php');
        touch($this->directory . '/src/Types', $time);

        self::assertSame($version, $this->finder()->filesVersion());
        self::assertSame([$version, $files], $this->request());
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

        // Known without iterating the finder, even though the directory has only just changed.
        self::assertSame($before[0], $this->finder()->filesVersion());
        self::assertSame($before, $this->request());

        $this->letTimePass();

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

    public function testDirectoryTimeMovedWithTheSameFiles(): void
    {
        $before = $this->request();
        $time = time() - 500;
        touch($this->directory . '/src/Types', $time);

        self::assertSame($before[0], $this->finder()->filesVersion());

        // The list is stored with the new time without iterating the finder, so only another walk could find this file.
        file_put_contents($this->directory . '/src/Types/C.php', '<?php');
        touch($this->directory . '/src/Types', $time);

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

    public function testFileAddedToEmptyDirectory(): void
    {
        $this->assertChange(
            fn () => file_put_contents($this->directory . '/src/Types/Empty/C.php', '<?php'),
            added: ['/src/Types/Empty/C.php'],
        );
    }

    public function testFileAddedToLinkedDirectory(): void
    {
        $this->assertChange(
            fn () => file_put_contents($this->directory . '/linked/C.php', '<?php'),
            added: ['/src/Link/C.php'],
        );
    }

    public function testTargetOfDanglingLinkAppears(): void
    {
        symlink($this->directory . '/later', $this->directory . '/src/Types/Later');
        $this->letTimePass();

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
        $this->letTimePass();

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
    #[TestWith(['/src/Release'])]
    #[TestWith(['/src'])]
    public function testLinkLedToAnotherDirectoryWithTheSameTimes(string $link): void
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
        $this->letTimePass();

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
        $this->letTimePass();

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

        // The list is stored all the same, so only another walk could find this file.
        $time = filemtime($this->directory . '/src/Types');
        file_put_contents($this->directory . '/src/Types/C.php', '<?php');
        touch($this->directory . '/src/Types', $time);

        self::assertSame($version, $this->finder()->filesVersion());
        self::assertSame([$version, $files], $this->request());

        unlink($this->directory . '/src/Types/C.php');
        touch($this->directory . '/src/Types', $time);

        $this->assertChange(static fn () => chmod($file, 0644), added: ['/src/Types/A.php']);
    }

    public function testUnreadableFileAdded(): void
    {
        [$version, $files] = $this->request();

        file_put_contents($this->directory . '/src/Types/C.php', '<?php');
        $this->makeUnreadable($this->directory . '/src/Types/C.php');
        $this->letTimePass();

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

    /** Making a file unreadable moves no time, so it takes an iteration to notice. */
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
        $this->letTimePass();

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
        $this->letTimePass();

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
        $this->letTimePass();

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
        $this->letTimePass();

        $this->assertChange(
            fn () => $this->loader->addPsr4('SnapshotFileFinderTest\\Other\\', $this->directory . '/other'),
            added: ['/other/C.php'],
        );
    }

    public function testFileAddedInTheSecondOfTheWalk(): void
    {
        // A time ahead of the clock stands for the second of the walk, which the test could otherwise outlive.
        $time = time() + 60;
        touch($this->directory . '/src/Types', $time);

        [$version, $files] = $this->request();

        self::assertNotNull($version);

        // The list wasn't stored, as the time of the directory can't tell that this file was added.
        file_put_contents($this->directory . '/src/Types/C.php', '<?php');
        touch($this->directory . '/src/Types', $time);

        self::assertNull($this->finder()->filesVersion());

        [$versionAfter, $filesAfter] = $this->request();

        self::assertNotNull($versionAfter);
        self::assertNotSame($version, $versionAfter);
        self::assertSame([...$files, '/src/Types/C.php'], $filesAfter);

        $this->letTimePass();

        self::assertSame([$versionAfter, $filesAfter], $this->request());
        self::assertSame($versionAfter, $this->finder()->filesVersion());
    }

    /** The clock of a mounted filesystem may run behind, and some filesystems only keep even seconds. */
    #[TestWith([0])]
    #[TestWith([1])]
    #[TestWith([2])]
    public function testDirectoryChangedJustBeforeTheWalk(int $secondsBefore): void
    {
        do {
            $this->cache->clear();
            $time = time();
            touch($this->directory . '/src/Types', $time - $secondsBefore);
            $this->request();
        } while ($time !== time());

        // Nothing was stored, so the next request has no list to go by.
        self::assertNull($this->finder()->filesVersion());
    }

    public function testAutoloadMapWrittenInTheSecondOfTheWalk(): void
    {
        touch($this->directory . '/vendor/composer/autoload_psr4.php', time() + 60);

        self::assertNull($this->request()[0]);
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

    public function testFilteredFindersShareOneWalk(): void
    {
        $finder = $this->finder();
        $files = $this->files($finder);

        file_put_contents($this->directory . '/src/Types/C.php', '<?php');

        self::assertSame($files, $this->files($finder));
        self::assertNotSame($files, $this->files($this->finder()));
    }

    public function testRequestsWalkingAtOnceAgreeOnVersion(): void
    {
        [$version] = $this->request();
        $this->cache->clear();

        self::assertSame($version, $this->request()[0]);
    }

    /**
     * Checks that the change is seen by the next request, and that the version it leads to is a new one.
     *
     * @param list<string> $added
     * @param list<string> $removed
     */
    private function assertChange(callable $change, array $added = [], array $removed = []): void
    {
        [$version, $files] = $this->request();

        self::assertNotNull($version);

        $change();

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

    /** Moves the times of what was just written out of the current second, to a new one, and leaves the others alone. */
    private function letTimePass(): void
    {
        clearstatcache();
        $time = time() - 1000 + $this->secondsPassed++;

        foreach ($this->paths($this->directory) as $path => $file) {
            if ($file->isLink() || $file->getMTime() < time() - 100) {
                continue;
            }

            touch($path, $time);
        }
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

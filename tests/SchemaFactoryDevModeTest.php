<?php

declare(strict_types=1);

namespace TheCodingMachine\GraphQLite\Tests;

use Composer\Autoload\ClassLoader;
use DateTimeImmutable;
use FilesystemIterator;
use Kcs\ClassFinder\Finder\ComposerFinder;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use ReflectionProperty;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Cache\Psr16Cache;
use TheCodingMachine\GraphQLite\Cache\FilesSnapshot;
use TheCodingMachine\GraphQLite\Containers\BasicAutoWiringContainer;
use TheCodingMachine\GraphQLite\Containers\EmptyContainer;
use TheCodingMachine\GraphQLite\Schema;
use TheCodingMachine\GraphQLite\SchemaFactory;
use TheCodingMachine\GraphQLite\Tests\Discovery\ForgetsRegisteredLoaders;
use TheCodingMachine\GraphQLite\Types\ID;
use UnexpectedValueException;

use function array_filter;
use function array_keys;
use function array_unique;
use function array_values;
use function array_walk_recursive;
use function clearstatcache;
use function count;
use function dirname;
use function escapeshellarg;
use function exec;
use function implode;
use function is_dir;
use function is_link;
use function is_readable;
use function preg_grep;
use function Safe\chmod;
use function Safe\file_get_contents;
use function Safe\file_put_contents;
use function Safe\filemtime;
use function Safe\json_decode;
use function Safe\mkdir;
use function Safe\realpath;
use function Safe\rmdir;
use function Safe\symlink;
use function Safe\touch;
use function Safe\unlink;
use function sort;
use function sprintf;
use function sys_get_temp_dir;
use function time;
use function ucfirst;
use function uniqid;
use function var_export;

use const PHP_BINARY;

/** Builds a schema again and again from the same cache, the way the requests of a development server do. */
#[CoversClass(SchemaFactory::class)]
class SchemaFactoryDevModeTest extends TestCase
{
    use ForgetsRegisteredLoaders;

    private string $directory;
    private string $namespace;
    private ArrayAdapter $arrayAdapter;
    private Psr16Cache $cache;
    private ClassLoader $loader;
    private string|null $unreadableDirectory = null;

    protected function setUp(): void
    {
        $this->directory = realpath(sys_get_temp_dir()) . '/' . uniqid('graphqlite', true);
        $this->arrayAdapter = new ArrayAdapter();
        $this->cache = new Psr16Cache($this->arrayAdapter);

        // Each test declares its own classes, as PHP can't declare one twice.
        $this->namespace = uniqid('SchemaFactoryDevMode');
        $this->loader = $this->newLoader($this->directory . '/vendor');
    }

    protected function tearDown(): void
    {
        $this->loader->unregister();

        if ($this->unreadableDirectory !== null) {
            chmod($this->unreadableDirectory, 0755);
        }

        foreach ($this->paths() as $path => $file) {
            $file->isDir() && ! $file->isLink() ? rmdir($path) : unlink($path);
        }

        rmdir($this->directory);
    }

    /** The time of the directory is put back, as a filesystem shared with a container may go on reporting the old one. */
    public function testAddedAndDeletedControllerWithTheDirectoryTimePutBack(): void
    {
        $this->writeQuery('src', 'foo');
        $time = filemtime($this->directory . '/src');

        self::assertSame(['foo'], $this->queries());

        $this->writeQuery('src', 'bar');
        touch($this->directory . '/src', $time);

        self::assertSame(['bar', 'foo'], $this->queries());

        unlink($this->directory . '/src/Bar.php');
        touch($this->directory . '/src', $time);

        self::assertSame(['foo'], $this->queries());
    }

    /**
     * @param string $unreadableDirectory The searched directory, or one inside it
     * @param bool $isBuiltBefore Whether the directory could be read by an earlier build
     */
    #[TestWith(['src', true])]
    #[TestWith(['src', false])]
    #[TestWith(['src/Admin', true])]
    #[TestWith(['src/Admin', false])]
    public function testUnreadableDirectoryFailsUntilItCanBeRead(string $unreadableDirectory, bool $isBuiltBefore): void
    {
        $this->writeQuery('src', 'foo');
        $this->writeQuery('src/Admin', 'bar', 'Admin');

        if ($isBuiltBefore) {
            self::assertSame(['bar', 'foo'], $this->queries());
        }

        $directory = $this->directory . '/' . $unreadableDirectory;
        $this->unreadableDirectory = $directory;
        chmod($directory, 0);
        clearstatcache();

        if (is_readable($directory)) {
            self::markTestSkipped('This user can read any directory.');
        }

        for ($i = 0; $i < 2; $i++) {
            try {
                $this->queries();
                self::fail('The directory cannot be read, so the schema should have failed.');
            } catch (UnexpectedValueException $exception) {
                self::assertStringContainsString($directory . ')', $exception->getMessage());
            }
        }

        chmod($directory, 0755);

        self::assertSame(['bar', 'foo'], $this->queries());
        self::assertSame(['bar', 'foo'], $this->queries());
    }

    /** @param int $fileMode Whether PHP could read the file that the directory takes the place of */
    #[TestWith([0644])]
    #[TestWith([0])]
    public function testFileReplacedByAnUnreadableDirectoryOfTheSameName(int $fileMode): void
    {
        $path = $this->directory . '/src/Bar.php';
        $this->writeQuery('src', 'foo');
        $this->writeQuery('src', 'bar');
        chmod($path, $fileMode);
        $this->queries();

        unlink($path);
        mkdir($path);
        $this->unreadableDirectory = $path;
        chmod($path, 0);
        clearstatcache();

        if (is_readable($path)) {
            self::markTestSkipped('This user can read any directory.');
        }

        for ($i = 0; $i < 2; $i++) {
            try {
                $this->queries();
                self::fail('The directory cannot be read, so the schema should have failed.');
            } catch (UnexpectedValueException $exception) {
                self::assertStringContainsString($path . ')', $exception->getMessage());
            }
        }

        chmod($path, 0755);

        self::assertSame(['foo'], $this->queries());
        self::assertSame(['foo'], $this->queries());
    }

    public function testProdModeStoresNoFileList(): void
    {
        $this->writeQuery('src', 'foo');

        $this->factory()->prodMode()->createSchema()->assertValid();
        self::assertSame([], $this->storedFileLists());

        $this->factory()->createSchema()->assertValid();
        self::assertCount(1, $this->storedFileLists());
    }

    public function testEditBetweenTwoBuildsOfOneProcess(): void
    {
        $this->writeItemQuery(ID::class);
        self::assertSame('[ID!]!', $this->itemsType($this->factory()->createSchema()));

        // The class is loaded for good, but the import its docblock relies on is read from the file.
        $this->writeItemQuery(DateTimeImmutable::class);
        self::assertSame('[DateTime!]!', $this->itemsType($this->factory()->createSchema()));
    }

    public function testFileEditedDuringABuildIsSeenAsChangedByTheNextOne(): void
    {
        $this->writeItemQuery(ID::class);
        $file = $this->directory . '/src/Items.php';
        $time = filemtime($file);

        // The first list is computed here, the others and the docblock once the schema is used.
        $schema = $this->factory()->createSchema();
        touch($file, $time + 1);
        clearstatcache();
        $this->itemsType($schema);

        $times = [];
        $dependencies = new ReflectionProperty(FilesSnapshot::class, 'dependencies');

        foreach (array_keys($this->arrayAdapter->getValues()) as $key) {
            $value = [$this->arrayAdapter->getItem($key)->get()];
            array_walk_recursive($value, static function (mixed $snapshot, int|string $name) use (&$times, $dependencies, $file): void {
                $recorded = $snapshot instanceof FilesSnapshot ? $dependencies->getValue($snapshot) : [];

                if (isset($recorded[$file])) {
                    $times[$name][] = $recorded[$file];
                }
            });
        }

        // One for each of the lists, and one for each class bound value.
        self::assertGreaterThan(1, count($times['dependencies']));
        self::assertSame([$time], array_values(array_unique($times['dependencies'])));
        self::assertSame([$time], array_values(array_unique($times['snapshot'])));
    }

    /** @param bool $isGiven Whether the finder is given the loader, or picks it among the autoload functions */
    #[TestWith([true])]
    #[TestWith([false])]
    public function testLoaderWithoutVendorDirectory(bool $isGiven): void
    {
        $this->loader->unregister();
        $this->loader = $this->newLoader(null);
        $newFinder = fn () => new ComposerFinder($isGiven ? $this->loader : null);
        $this->writeQuery('src', 'foo');
        $this->writeQuery('other', 'bar', 'Other');
        $this->writeQuery('mapped', 'baz', 'Mapped');

        self::assertSame(['foo'], $this->queries($newFinder()));
        self::assertSame(['foo'], $this->queries($newFinder()));

        $this->loader->addPsr4($this->namespace . '\\Other\\', $this->directory . '/other');
        self::assertSame(['bar', 'foo'], $this->queries($newFinder()));

        $this->loader->addClassMap([$this->namespace . '\\Mapped\\Baz' => $this->directory . '/mapped/Baz.php']);
        self::assertSame(['bar', 'baz', 'foo'], $this->queries($newFinder()));
    }

    public function testFindersOfDifferentDirectoriesShareACache(): void
    {
        $this->loader->addPsr4($this->namespace . '\\Other\\', $this->directory . '/other');
        $this->writeQuery('src', 'foo');
        $this->writeQuery('other', 'bar', 'Other');

        $source = $this->directory . '/src';
        $other = $this->directory . '/other';
        $in = fn (string ...$directories) => (new ComposerFinder($this->loader))->in($directories);

        // Twice, as the second time each has its own entries to go by.
        for ($i = 0; $i < 2; $i++) {
            self::assertSame(['foo'], $this->queries($in($source)));
            self::assertSame(['bar'], $this->queries($in($other)));
            self::assertSame(['bar', 'foo'], $this->queries($in($source, $other)));
            self::assertSame(['bar', 'foo'], $this->queries());
        }
    }

    public function testFinderWithoutDirectoriesIsBuiltFirst(): void
    {
        $this->loader->addPsr4($this->namespace . '\\Other\\', $this->directory . '/other');
        $this->writeQuery('src', 'foo');
        $this->writeQuery('other', 'bar', 'Other');

        self::assertSame(['bar', 'foo'], $this->queries());
        self::assertSame(['foo'], $this->queries((new ComposerFinder($this->loader))->in($this->directory . '/src')));
        self::assertSame(['bar', 'foo'], $this->queries());
    }

    public function testFinderStartsToSkipBogonFiles(): void
    {
        $this->loader->addPsr4($this->namespace . '\\Bogon\\', $this->directory . '/guzzlehttp/guzzle/src');
        $this->writeQuery('src', 'foo');
        $this->writeQuery('guzzlehttp/guzzle/src', 'functions', 'Bogon', 'functions');

        self::assertSame(['foo', 'functions'], $this->queries());
        self::assertSame(['foo'], $this->queries((new ComposerFinder($this->loader))->skipBogonFiles()));
    }

    public function testFinderWithAFilterThatCannotBeSerialized(): void
    {
        $this->writeQuery('src', 'foo');
        $finder = (new ComposerFinder($this->loader))->filter(static fn () => true);

        self::assertSame(['foo'], $this->queries($finder));
        self::assertSame(['foo'], $this->queries($finder));
    }

    /** PHP numbers anonymous classes in the order it compiles them, which differs from one request to the next. */
    public function testFinderWithAnAnonymousFilter(): void
    {
        $this->writeQuery('src', 'foo');
        file_put_contents($this->directory . '/filters.php', <<<'PHP'
            <?php
            return [
                new class { public function __invoke(): bool { return true; } },
                new class { public function __invoke(): bool { return false; } },
            ];
            PHP);
        $filters = require $this->directory . '/filters.php';
        $sameFilters = require $this->directory . '/filters.php';
        self::assertNotSame($filters[0]::class, $sameFilters[0]::class);

        $finder = fn (callable $filter) => (new ComposerFinder($this->loader))->filter($filter);

        self::assertSame(['foo'], $this->queries($finder($filters[0])));
        self::assertSame(['foo'], $this->queries($finder($sameFilters[0])));
        self::assertCount(1, $this->storedFileLists());

        self::assertNotContains('foo', $this->queries($finder($filters[1])));
        self::assertCount(2, $this->storedFileLists());
    }

    public function testTargetOfLinkedFileGoesAndComesBack(): void
    {
        $this->writeQuery('src', 'foo');
        $this->writeQuery('shared', 'linked');
        symlink($this->directory . '/shared/Linked.php', $this->directory . '/src/Linked.php');

        self::assertSame(['foo', 'linked'], $this->queries());

        unlink($this->directory . '/shared/Linked.php');
        self::assertSame(['foo'], $this->queries());
        self::assertSame(['foo'], $this->queries());

        $this->writeQuery('shared', 'linked');
        self::assertSame(['foo', 'linked'], $this->queries());
        self::assertSame(['foo', 'linked'], $this->queries());
    }

    public function testFileReplacedByADirectoryOfTheSameNameAndBack(): void
    {
        $file = $this->directory . '/src/Bar.php';
        $this->writeQuery('src', 'foo');
        $this->writeQuery('src', 'bar');

        self::assertSame(['bar', 'foo'], $this->queriesOfNewProcess());

        unlink($file);
        mkdir($file);
        self::assertSame(['foo'], $this->queriesOfNewProcess());
        self::assertSame(['foo'], $this->queriesOfNewProcess());

        rmdir($file);
        $this->writeQuery('src', 'bar');
        self::assertSame(['bar', 'foo'], $this->queriesOfNewProcess());
        self::assertSame(['bar', 'foo'], $this->queriesOfNewProcess());
    }

    /**
     * @param string $link The link that is moved, which is or holds the searched directory
     * @param string $source The searched directory, relative to the one the link leads to
     */
    #[TestWith(['src/Linked', ''])]
    #[TestWith(['package', '/src'])]
    public function testLinkMovedToTheSameClassWithAQuery(string $link, string $source): void
    {
        $namespace = $this->namespace . '\\Linked';
        $this->writeQuery('src', 'foo');
        $this->write('releases/one' . $source, 'Linked', '', $namespace);
        $this->writeQuery('releases/two' . $source, 'linked', 'Linked');
        $this->loader->addPsr4($namespace . '\\', $this->directory . '/' . $link . $source);

        $queriesOnceLinkedTo = function (string $release) use ($link): array {
            $path = $this->directory . '/' . $link;

            if (is_link($path)) {
                unlink($path);
            }

            symlink($this->directory . '/releases/' . $release, $path);

            return $this->queriesOfNewProcess();
        };

        self::assertSame(['foo'], $queriesOnceLinkedTo('one'));
        self::assertSame(['foo'], $this->queriesOfNewProcess());
        self::assertSame(['foo', 'linked'], $queriesOnceLinkedTo('two'));
        self::assertSame(['foo', 'linked'], $this->queriesOfNewProcess());
        self::assertSame(['foo'], $queriesOnceLinkedTo('one'));
    }

    /** @return list<string> */
    private function queries(ComposerFinder|null $finder = null): array
    {
        $names = $this->factory($finder)->createSchema()->getQueryType()?->getFieldNames() ?? [];
        sort($names);

        return $names;
    }

    /**
     * Same as {@see queries()}, for a class that is declared by another file from one build to the next.
     *
     * @return list<string>
     */
    private function queriesOfNewProcess(): array
    {
        $script = sprintf(
            <<<'PHP'
                require %s;
                $loader = new Composer\Autoload\ClassLoader(%s);
                foreach (%s as $prefix => $directories) {
                    $loader->addPsr4($prefix, $directories);
                }
                $loader->register();
                $cache = new Symfony\Component\Cache\Psr16Cache(new Symfony\Component\Cache\Adapter\FilesystemAdapter(directory: %s));
                $container = new TheCodingMachine\GraphQLite\Containers\BasicAutoWiringContainer(new TheCodingMachine\GraphQLite\Containers\EmptyContainer());
                $schema = (new TheCodingMachine\GraphQLite\SchemaFactory($cache, $container))
                    ->setFinder(new Kcs\ClassFinder\Finder\ComposerFinder($loader))
                    ->addNamespace(%s)
                    ->createSchema();
                echo json_encode($schema->getQueryType()->getFieldNames());
                PHP,
            var_export(dirname(__DIR__) . '/vendor/autoload.php', true),
            var_export($this->directory . '/vendor', true),
            var_export($this->loader->getPrefixesPsr4(), true),
            var_export($this->directory . '/cache', true),
            var_export($this->namespace, true),
        );
        // A dependency may print PHP warnings, which must not end up in the JSON.
        $errorFile = $this->directory . '/errors.txt';
        exec(sprintf(
            '%s -d display_errors=stderr -r %s 2> %s',
            escapeshellarg(PHP_BINARY),
            escapeshellarg($script),
            escapeshellarg($errorFile),
        ), $output, $exitCode);
        self::assertSame(0, $exitCode, implode("\n", $output) . "\n" . file_get_contents($errorFile));

        $names = json_decode(implode('', $output), true);
        sort($names);

        return $names;
    }

    private function itemsType(Schema $schema): string
    {
        return (string) $schema->getQueryType()?->getField('items')->getType();
    }

    /** @return list<string> */
    private function storedFileLists(): array
    {
        return preg_grep('/classFinderDirectories/', array_keys($this->arrayAdapter->getValues())) ?: [];
    }

    private function factory(ComposerFinder|null $finder = null): SchemaFactory
    {
        return (new SchemaFactory($this->cache, new BasicAutoWiringContainer(new EmptyContainer())))
            ->setFinder($finder ?? new ComposerFinder($this->loader))
            ->addNamespace($this->namespace);
    }

    private function newLoader(string|null $vendorDirectory): ClassLoader
    {
        $loader = new ClassLoader($vendorDirectory);
        $loader->addPsr4($this->namespace . '\\', $this->directory . '/src');
        $loader->register(true);

        return $loader;
    }

    /** Writes a class with one query, which is declared in the given namespace under the one of the test. */
    private function writeQuery(string $directory, string $query, string $namespace = '', string|null $class = null): void
    {
        $this->write($directory, $class ?? ucfirst($query), sprintf(
            '#[\TheCodingMachine\GraphQLite\Annotations\Query] public function %s(): string { return ""; }',
            $query,
        ), implode('\\', array_filter([$this->namespace, $namespace])));
    }

    /** Writes a class with a query whose type comes from an import. */
    private function writeItemQuery(string $import): void
    {
        $this->write('src', 'Items', <<<'PHP'
            /** @return Item[] */
            #[\TheCodingMachine\GraphQLite\Annotations\Query]
            public function items(): array { return []; }
            PHP, $this->namespace, sprintf('use %s as Item;', $import));
    }

    private function write(string $directory, string $class, string $code, string $namespace, string $imports = ''): void
    {
        if (! is_dir($this->directory . '/' . $directory)) {
            mkdir($this->directory . '/' . $directory, recursive: true);
        }

        file_put_contents(
            $this->directory . '/' . $directory . '/' . $class . '.php',
            sprintf("<?php\nnamespace %s;\n%s\nclass %s {\n%s\n}\n", $namespace, $imports, $class, $code),
        );
        $this->letTimePass();
    }

    /** Moves the times of what was just written to an earlier second, a new one each time, and leaves the others alone. */
    private function letTimePass(): void
    {
        static $secondsPassed = 0;

        clearstatcache();
        $time = time() - 100_000 + $secondsPassed++;

        foreach ($this->paths() as $path => $file) {
            if ($file->isLink() || $file->getMTime() < time() - 10_000) {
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
}

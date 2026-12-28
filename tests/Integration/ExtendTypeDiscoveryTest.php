<?php

declare(strict_types=1);

namespace TheCodingMachine\GraphQLite\Tests\Integration;

use ArrayObject;
use GraphQL\Utils\SchemaPrinter;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\SimpleCache\CacheInterface;
use ReflectionClass;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Cache\Psr16Cache;
use TheCodingMachine\GraphQLite\Containers\BasicAutoWiringContainer;
use TheCodingMachine\GraphQLite\Containers\EmptyContainer;
use TheCodingMachine\GraphQLite\SchemaFactory;
use TheCodingMachine\GraphQLite\Security\VoidAuthenticationService;
use TheCodingMachine\GraphQLite\Security\VoidAuthorizationService;
use TheCodingMachine\GraphQLite\Tests\Fixtures\Integration\Types\ExtendedContactType;

use function array_filter;
use function count;
use function filemtime;
use function str_starts_with;
use function touch;

/** The classes with #[ExtendType] are found in one pass over the files, however many types they extend. */
final class ExtendTypeDiscoveryTest extends TestCase
{
    /** @return iterable<string, array{bool}> */
    public static function modes(): iterable
    {
        yield 'dev mode' => [true];
        yield 'prod mode' => [false];
    }

    #[DataProvider('modes')]
    public function testGoesThroughTheFilesOnce(bool $devMode): void
    {
        /** @var ArrayObject<int, string> $writes */
        $writes = new ArrayObject();
        $cache = new class (new ArrayAdapter(), $writes) extends Psr16Cache {
            /** @param ArrayObject<int, string> $writes */
            public function __construct(ArrayAdapter $adapter, private readonly ArrayObject $writes)
            {
                parent::__construct($adapter);
            }

            public function set($key, $value, $ttl = null): bool
            {
                $this->writes[] = $key;

                return parent::set($key, $value, $ttl);
            }
        };

        $this->printedSchema($cache, $devMode);

        // A pass over the files stores what it found once it is through them.
        $this->assertSame(1, $this->writes($writes, 'classToExtendAnnotations.'));
        $this->assertSame(1, $this->writes($writes, 'extendTypeClasses.'));
    }

    #[DataProvider('modes')]
    public function testExtendsTheSameWithAndWithoutACache(bool $devMode): void
    {
        $cache = new Psr16Cache(new ArrayAdapter());

        $withoutCache = $this->printedSchema($cache, $devMode);

        $this->assertStringContainsString('uppercaseName', $withoutCache);
        $this->assertSame($withoutCache, $this->printedSchema($cache, $devMode));
    }

    public function testExtendsTheSameOnceAnExtendTypeClassHasChanged(): void
    {
        $cache = new Psr16Cache(new ArrayAdapter());
        $schema = $this->printedSchema($cache, true);

        $fileName = (string) (new ReflectionClass(ExtendedContactType::class))->getFileName();
        touch($fileName, (int) filemtime($fileName) + 1);

        $this->assertSame($schema, $this->printedSchema($cache, true));
    }

    private function printedSchema(CacheInterface $cache, bool $devMode): string
    {
        $factory = new SchemaFactory($cache, new BasicAutoWiringContainer(new EmptyContainer()));
        $factory->setAuthenticationService(new VoidAuthenticationService());
        $factory->setAuthorizationService(new VoidAuthorizationService());
        $factory->addNamespace('TheCodingMachine\\GraphQLite\\Tests\\Fixtures\\Integration');
        $factory->devMode($devMode);

        return SchemaPrinter::doPrint($factory->createSchema());
    }

    /** @param ArrayObject<int, string> $writes */
    private function writes(ArrayObject $writes, string $keyPrefix): int
    {
        return count(array_filter($writes->getArrayCopy(), static fn (string $key): bool => str_starts_with($key, $keyPrefix)));
    }
}

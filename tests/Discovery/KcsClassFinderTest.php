<?php

namespace TheCodingMachine\GraphQLite\Tests\Discovery;

use Composer\Autoload\ClassLoader;
use Kcs\ClassFinder\Finder\ComposerFinder;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Cache\Psr16Cache;
use TheCodingMachine\GraphQLite\Cache\ModificationTimes;
use TheCodingMachine\GraphQLite\Discovery\ClassFinder;
use TheCodingMachine\GraphQLite\Discovery\KcsClassFinder;
use TheCodingMachine\GraphQLite\Discovery\SnapshotFileFinder;
use TheCodingMachine\GraphQLite\Tests\Fixtures\TestType;
use TheCodingMachine\GraphQLite\Tests\Fixtures\Types\AbstractFooType;
use TheCodingMachine\GraphQLite\Tests\Fixtures\Types\EnumType;
use TheCodingMachine\GraphQLite\Tests\Fixtures\Types\FooExtendType;
use TheCodingMachine\GraphQLite\Tests\Fixtures\Types\FooType;
use TheCodingMachine\GraphQLite\Tests\Fixtures\Types\GetterSetterType;
use TheCodingMachine\GraphQLite\Tests\Fixtures\Types\MagicGetterSetterType;
use TheCodingMachine\GraphQLite\Tests\Fixtures\Types\NoTypeAnnotation;
use TheCodingMachine\GraphQLite\Tests\Fixtures\Types\TestFactory;

#[CoversClass(KcsClassFinder::class)]
class KcsClassFinderTest extends TestCase
{
    public function testYieldsGivenClasses(): void
    {
        $namespaces = 'TheCodingMachine\GraphQLite\Tests\Fixtures\Types';
        $finder = new KcsClassFinder(
            (new ComposerFinder())->inNamespace($namespaces),
            md5($namespaces)
        );

        $finderWithPath = $finder->withPathFilter(fn (string $path) => str_contains($path, 'FooExtendType.php'));

        $this->assertFoundClasses([
            TestFactory::class,
            GetterSetterType::class,
            FooType::class,
            MagicGetterSetterType::class,
            FooExtendType::class,
            NoTypeAnnotation::class,
            AbstractFooType::class,
            EnumType::class,
        ], $finder);

        $this->assertFoundClasses([
            FooExtendType::class,
        ], $finderWithPath);
    }

    public function testFilesVersionIsNullWithoutSnapshotFileFinder(): void
    {
        $finder = new KcsClassFinder(
            (new ComposerFinder())->inNamespace('TheCodingMachine\GraphQLite\Tests\Fixtures\Types'),
            'hash',
        );
        iterator_to_array($finder);

        $this->assertNull($finder->filesVersion());
    }

    public function testYieldsSameClassesFromStoredFiles(): void
    {
        $cache = new Psr16Cache(new ArrayAdapter());
        $newFinder = static function () use ($cache): KcsClassFinder {
            $loader = array_values(ClassLoader::getRegisteredLoaders())[0];
            $fileFinder = new SnapshotFileFinder($cache, 'hash', new ModificationTimes(), $loader);

            return new KcsClassFinder(
                (new ComposerFinder($loader))->withFileFinder($fileFinder)->inNamespace('TheCodingMachine\GraphQLite\Tests\Fixtures\Types'),
                'hash',
                $fileFinder,
            );
        };

        $walked = array_keys(iterator_to_array($newFinder()));

        $this->assertContains(FooType::class, $walked);
        $this->assertSame($walked, array_keys(iterator_to_array($newFinder())));
    }

    private function assertFoundClasses(array $expectedClasses, ClassFinder $classFinder): void
    {
        $result = iterator_to_array($classFinder);

        $this->assertContainsOnlyInstancesOf(\ReflectionClass::class, $result);
        $this->assertEqualsCanonicalizing($expectedClasses, array_keys($result));
    }
}

<?php

declare(strict_types=1);

namespace TheCodingMachine\GraphQLite\Tests;

use Kcs\ClassFinder\Finder\ComposerFinder;
use Psr\Container\ContainerInterface;
use ReflectionClass;
use Symfony\Component\Cache\Adapter\NullAdapter;
use Symfony\Component\Cache\Psr16Cache;
use TheCodingMachine\GraphQLite\Containers\BasicAutoWiringContainer;
use TheCodingMachine\GraphQLite\Containers\EmptyContainer;
use TheCodingMachine\GraphQLite\Discovery\Cache\HardClassFinderComputedCache;
use TheCodingMachine\GraphQLite\Discovery\KcsClassFinder;
use TheCodingMachine\GraphQLite\Discovery\StaticClassFinder;
use TheCodingMachine\GraphQLite\FieldsBuilder;
use TheCodingMachine\GraphQLite\GlobControllerQueryProvider;
use TheCodingMachine\GraphQLite\Middlewares\FieldMiddlewarePipe;
use TheCodingMachine\GraphQLite\Middlewares\InputFieldMiddlewarePipe;
use TheCodingMachine\GraphQLite\NamingStrategy;
use TheCodingMachine\GraphQLite\Tests\Fixtures\LazyRootFields\PlainController;
use TheCodingMachine\GraphQLite\Tests\Fixtures\TestController;

use function array_diff_key;
use function array_keys;
use function md5;

class GlobControllerQueryProviderTest extends AbstractQueryProvider
{
    public function testGlob(): void
    {
        $controller = new TestController();

        $container = new class ([TestController::class => $controller]) implements ContainerInterface {
            /** @var array */
            private $controllers;

            public function __construct(array $controllers)
            {
                $this->controllers = $controllers;
            }

            public function get($id): mixed
            {
                return $this->controllers[$id];
            }

            public function has($id): bool
            {
                return isset($this->controllers[$id]);
            }
        };

        $namespace = 'TheCodingMachine\\GraphQLite\\Tests\\Fixtures';
        $finder = new ComposerFinder();
        $finder->inNamespace($namespace);
        $finder->filter(static fn (ReflectionClass $class) => $class->getNamespaceName() === $namespace); // Fix for recursive:false
        $hash = md5($namespace);

        $globControllerQueryProvider = new GlobControllerQueryProvider(
            $this->getFieldsBuilder(),
            $container,
            $this->getAnnotationReader(),
            new KcsClassFinder($finder, $hash),
            new HardClassFinderComputedCache(new Psr16Cache(new NullAdapter())),
        );

        $queries = $globControllerQueryProvider->getQueries();
        $this->assertCount(9, $queries);

        $mutations = $globControllerQueryProvider->getMutations();
        $this->assertCount(2, $mutations);

        $subscriptions = $globControllerQueryProvider->getSubscriptions();
        $this->assertCount(2, $subscriptions);
    }

    /** A subclass that filters the fields of a controller has to be asked for them. */
    public function testQueryRemovedByASubclassOfFieldsBuilderIsNotFound(): void
    {
        $fieldsBuilder = new class (
            $this->getAnnotationReader(),
            $this->getTypeMapper(),
            $this->getArgumentResolver(),
            $this->getTypeResolver(),
            $this->getDocBlockFactory(),
            new NamingStrategy(),
            $this->getRootTypeMapper(),
            $this->getParameterMiddlewarePipe(),
            new FieldMiddlewarePipe(),
            new InputFieldMiddlewarePipe(),
        ) extends FieldsBuilder {
            public function getQueries(object $controller): array
            {
                return array_diff_key(parent::getQueries($controller), ['plain' => true]);
            }
        };

        $queryProvider = new GlobControllerQueryProvider(
            $fieldsBuilder,
            new BasicAutoWiringContainer(new EmptyContainer()),
            $this->getAnnotationReader(),
            new StaticClassFinder([PlainController::class]),
            new HardClassFinderComputedCache(new Psr16Cache(new NullAdapter())),
        );

        $this->assertSame(['named'], array_keys($queryProvider->getQueries()));
        $this->assertNull($queryProvider->findQuery('plain'));
    }
}

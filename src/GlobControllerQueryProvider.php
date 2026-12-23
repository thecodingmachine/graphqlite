<?php

declare(strict_types=1);

namespace TheCodingMachine\GraphQLite;

use GraphQL\Type\Definition\FieldDefinition;
use Psr\Container\ContainerInterface;
use ReflectionClass;
use ReflectionMethod;
use TheCodingMachine\GraphQLite\Annotations\AbstractGraphQLElement;
use TheCodingMachine\GraphQLite\Annotations\Mutation;
use TheCodingMachine\GraphQLite\Annotations\Query;
use TheCodingMachine\GraphQLite\Annotations\Subscription;
use TheCodingMachine\GraphQLite\Discovery\Cache\ClassFinderComputedCache;
use TheCodingMachine\GraphQLite\Discovery\ClassFinder;

use function array_diff_key;
use function array_filter;

/**
 * Scans all the classes in a given namespace of the main project (not the vendor directory).
 * Analyzes all classes and detects "Query", "Mutation", and "Subscription" annotations.
 *
 * Assumes that the container contains a class whose identifier is the same as the class name.
 *
 * @phpstan-type ControllerIndex array{controllers: list<class-string>, declaredIn: array<class-string<AbstractGraphQLElement>, array<string, class-string>>}
 */
final class GlobControllerQueryProvider implements LazyQueryProviderInterface
{
    private const OPERATIONS = [Query::class, Mutation::class, Subscription::class];

    /**
     * The controllers, and which of them declares each root field
     *
     * The field names are the declared ones, before any field middleware runs. An operation type is left out when two of
     * its fields are declared under one name, so that the complete list is built, which refuses the duplicate.
     *
     * @var ControllerIndex|null
     */
    private array|null $index = null;

    private AggregateControllerQueryProvider|null $aggregateControllerQueryProvider = null;

    /** @param ContainerInterface $container The container we will fetch controllers from. */
    public function __construct(
        private readonly FieldsBuilder $fieldsBuilder,
        private readonly ContainerInterface $container,
        private readonly AnnotationReader $annotationReader,
        private readonly ClassFinder $classFinder,
        private readonly ClassFinderComputedCache $classFinderComputedCache,
    )
    {
    }

    private function getAggregateControllerQueryProvider(): AggregateControllerQueryProvider
    {
        $this->aggregateControllerQueryProvider ??= new AggregateControllerQueryProvider(
            $this->getIndex()['controllers'],
            $this->fieldsBuilder,
            $this->container,
        );

        return $this->aggregateControllerQueryProvider;
    }

    /** @return ControllerIndex */
    private function getIndex(): array
    {
        /** @phpstan-ignore return.type, assign.propertyType */
        return $this->index ??= $this->classFinderComputedCache->compute(
            $this->classFinder,
            'globQueryProvider.index',
            function (ReflectionClass $classReflection): array|null {
                if (
                    ! $classReflection->isInstantiable() ||
                    ! $this->hasOperations($classReflection) ||
                    ! $this->container->has($classReflection->getName())
                ) {
                    return null;
                }

                $fieldNames = [];
                foreach (self::OPERATIONS as $operation) {
                    $fieldNames[$operation] = $this->fieldsBuilder->getOperationNames($classReflection, $operation);
                }

                return [$classReflection->getName(), $fieldNames];
            },
            static function (array $entries): array {
                $controllers = [];
                $declaredIn = [];
                $duplicated = [];

                foreach (array_filter($entries) as [$controller, $fieldNames]) {
                    $controllers[] = $controller;
                    foreach ($fieldNames as $operation => $names) {
                        foreach ($names as $name) {
                            if (isset($declaredIn[$operation][$name])) {
                                $duplicated[$operation] = true;
                            }
                            $declaredIn[$operation][$name] = $controller;
                        }
                    }
                }

                return ['controllers' => $controllers, 'declaredIn' => array_diff_key($declaredIn, $duplicated)];
            },
        );
    }

    /** @param ReflectionClass<object> $reflectionClass */
    private function hasOperations(ReflectionClass $reflectionClass): bool
    {
        foreach ($reflectionClass->getMethods(ReflectionMethod::IS_PUBLIC) as $refMethod) {
            $queryAnnotation = $this->annotationReader->getGraphQLElementAnnotation($refMethod, Query::class);
            if ($queryAnnotation !== null) {
                return true;
            }
            $mutationAnnotation = $this->annotationReader->getGraphQLElementAnnotation($refMethod, Mutation::class);
            if ($mutationAnnotation !== null) {
                return true;
            }
            $subscriptionAnnotation = $this->annotationReader->getGraphQLElementAnnotation($refMethod, Subscription::class);
            if ($subscriptionAnnotation !== null) {
                return true;
            }
        }
        return false;
    }

    /** @return array<string,FieldDefinition> */
    public function getQueries(): array
    {
        return $this->getAggregateControllerQueryProvider()->getQueries();
    }

    /** @return array<string,FieldDefinition> */
    public function getMutations(): array
    {
        return $this->getAggregateControllerQueryProvider()->getMutations();
    }

    /** @return array<string,FieldDefinition> */
    public function getSubscriptions(): array
    {
        return $this->getAggregateControllerQueryProvider()->getSubscriptions();
    }

    public function findQuery(string $name): FieldDefinition|null
    {
        return $this->findField(Query::class, $name);
    }

    public function findMutation(string $name): FieldDefinition|null
    {
        return $this->findField(Mutation::class, $name);
    }

    public function findSubscription(string $name): FieldDefinition|null
    {
        return $this->findField(Subscription::class, $name);
    }

    /** @param class-string<AbstractGraphQLElement> $operation */
    private function findField(string $operation, string $name): FieldDefinition|null
    {
        $controller = $this->getIndex()['declaredIn'][$operation][$name] ?? null;
        if ($controller === null) {
            return null;
        }

        $field = $this->fieldsBuilder->getOperation($this->container->get($controller), $operation, $name);

        // A field middleware may have hidden or renamed it.
        return $field?->getName() === $name ? $field : null;
    }
}

<?php

declare(strict_types=1);

namespace TheCodingMachine\GraphQLite;

use Closure;
use GraphQL\Type\Definition\FieldDefinition;

use function array_filter;
use function array_map;
use function array_merge;
use function array_reverse;
use function is_array;
use function iterator_to_array;

/**
 * A query provider that aggregates several query providers together.
 */
class AggregateQueryProvider implements LazyQueryProviderInterface
{
    /** @var QueryProviderInterface[] */
    private array $queryProviders;

    /**
     * The complete lists of the providers that cannot be asked for one field, by operation type and provider
     *
     * @var array<string, array<int|string, array<mixed>>>
     */
    private array $completeLists = [];

    /** @param QueryProviderInterface[] $queryProviders */
    public function __construct(iterable $queryProviders)
    {
        $this->queryProviders = is_array($queryProviders)
            ? $queryProviders
            : iterator_to_array($queryProviders);
    }

    /** @return QueryField[] */
    public function getQueries(): array
    {
        $queriesArray = array_map(static function (QueryProviderInterface $queryProvider) {
            return $queryProvider->getQueries();
        }, $this->queryProviders);
        if ($queriesArray === []) {
            return [];
        }

        return array_merge(...$queriesArray);
    }

    /** @return QueryField[] */
    public function getMutations(): array
    {
        $mutationsArray = array_map(static function (QueryProviderInterface $queryProvider) {
            return $queryProvider->getMutations();
        }, $this->queryProviders);
        if ($mutationsArray === []) {
            return [];
        }

        return array_merge(...$mutationsArray);
    }

    /** @return QueryField[] */
    public function getSubscriptions(): array
    {
        $subscriptionsArray = array_map(static function (QueryProviderInterface $queryProvider) {
            return $queryProvider->getSubscriptions();
        }, $this->queryProviders);
        if ($subscriptionsArray === []) {
            return [];
        }

        return array_merge(...$subscriptionsArray);
    }

    public function findQuery(string $name): FieldDefinition|null
    {
        return $this->findField(
            'queries',
            $name,
            static fn (LazyQueryProviderInterface $queryProvider) => $queryProvider->findQuery($name),
            static fn (QueryProviderInterface $queryProvider) => $queryProvider->getQueries(),
        );
    }

    public function findMutation(string $name): FieldDefinition|null
    {
        return $this->findField(
            'mutations',
            $name,
            static fn (LazyQueryProviderInterface $queryProvider) => $queryProvider->findMutation($name),
            static fn (QueryProviderInterface $queryProvider) => $queryProvider->getMutations(),
        );
    }

    public function findSubscription(string $name): FieldDefinition|null
    {
        return $this->findField(
            'subscriptions',
            $name,
            static fn (LazyQueryProviderInterface $queryProvider) => $queryProvider->findSubscription($name),
            static fn (QueryProviderInterface $queryProvider) => $queryProvider->getSubscriptions(),
        );
    }

    /**
     * Returns the field that wins in the merged list, or null when only the merged list can tell.
     *
     * @param Closure(LazyQueryProviderInterface): (FieldDefinition|null) $find
     * @param Closure(QueryProviderInterface): array<mixed> $getAll
     */
    private function findField(string $operations, string $name, Closure $find, Closure $getAll): FieldDefinition|null
    {
        // A subclass may add or remove fields in getQueries() and its siblings.
        if (static::class !== self::class) {
            return null;
        }

        $this->completeLists[$operations] ??= array_map($getAll, array_filter(
            $this->queryProviders,
            fn (QueryProviderInterface $queryProvider) => ! $this->isLazy($queryProvider),
        ));

        // The lists are merged by key, then webonyx indexes the result by field name. Which field wins is only certain
        // here when both are the same.
        foreach ($this->completeLists[$operations] as $fields) {
            foreach ($fields as $key => $field) {
                $fieldName = match (true) {
                    $field instanceof FieldDefinition => $field->getName(),
                    is_array($field) => $field['name'] ?? $key,
                    default => $key,
                };
                if ($key !== $name && $fieldName !== $name) {
                    continue;
                }
                if ($key !== $fieldName || ! $field instanceof FieldDefinition) {
                    return null;
                }
            }
        }

        // The last provider wins in the merged list.
        foreach (array_reverse($this->queryProviders, true) as $index => $queryProvider) {
            if ($this->isLazy($queryProvider)) {
                // Its null can mean that it cannot tell, so no provider before it may answer.
                return $find($queryProvider);
            }

            $field = $this->completeLists[$operations][$index][$name] ?? null;
            if ($field instanceof FieldDefinition) {
                return $field;
            }
        }

        return null;
    }

    /**
     * Whether a provider can be asked for one field
     *
     * An aggregate inside this one is not: its null would have the complete list built for each field of the providers
     * before it.
     *
     * @phpstan-assert-if-true LazyQueryProviderInterface $queryProvider
     */
    private function isLazy(QueryProviderInterface $queryProvider): bool
    {
        return $queryProvider instanceof LazyQueryProviderInterface && ! $queryProvider instanceof self;
    }
}

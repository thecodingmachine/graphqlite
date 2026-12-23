<?php

declare(strict_types=1);

namespace TheCodingMachine\GraphQLite;

use GraphQL\Type\Definition\Directive;
use GraphQL\Type\Definition\Type;
use GraphQL\Type\SchemaConfig;
use TheCodingMachine\GraphQLite\Mappers\RecursiveTypeMapperInterface;
use TheCodingMachine\GraphQLite\Mappers\Root\RootTypeMapperInterface;
use TheCodingMachine\GraphQLite\Mappers\TypeNotFoundException;
use TheCodingMachine\GraphQLite\Types\RootObjectType;
use TheCodingMachine\GraphQLite\Types\TypeResolver;

/**
 * A GraphQL schema that takes into constructor argument a QueryProvider.
 *
 * TODO: turn this into a SchemaFactory (cleaner than extending a class)
 */
class Schema extends \GraphQL\Type\Schema
{
    /**
     * @param array<Directive> $directives Custom directive definitions to add alongside webonyx's
     *                                      standard ones.
     */
    public function __construct(
        QueryProviderInterface $queryProvider,
        RecursiveTypeMapperInterface $recursiveTypeMapper,
        TypeResolver $typeResolver,
        RootTypeMapperInterface $rootTypeMapper,
        SchemaConfig|null $config = null,
        array $directives = [],
    )
    {
        if ($config === null) {
            $config = SchemaConfig::create();
        }

        $lazyQueryProvider = $queryProvider instanceof LazyQueryProviderInterface ? $queryProvider : null;

        $query = new RootObjectType([
            'name' => 'Query',
            'fields' => static function () use ($queryProvider) {
                $queries = $queryProvider->getQueries();
                if (empty($queries)) {
                    return [
                        'dummyQuery' => [
                            'type' => Type::string(),
                            'description' => 'A placeholder query used by thecodingmachine/graphqlite when there are no declared queries.',
                            'resolve' => static function () {
                                return 'This is a placeholder query. Please create a query using the "Query" attribute.';
                            },
                        ],
                    ];
                }

                return $queries;
            },
        ], static fn (string $name) => $lazyQueryProvider?->findQuery($name));

        $mutation = new RootObjectType([
            'name' => 'Mutation',
            'fields' => static function () use ($queryProvider) {
                $mutations = $queryProvider->getMutations();
                if (empty($mutations)) {
                    return [
                        'dummyMutation' => [
                            'type' => Type::string(),
                            'description' => 'A placeholder query used by thecodingmachine/graphqlite when there are no declared mutations.',
                            'resolve' => static function () {
                                return 'This is a placeholder mutation. Please create a mutation using the "Mutation" attribute.';
                            },
                        ],
                    ];
                }

                return $mutations;
            },
        ], static fn (string $name) => $lazyQueryProvider?->findMutation($name));

        $subscription = new RootObjectType([
            'name' => 'Subscription',
            'fields' => static function () use ($queryProvider) {
                $subscriptions = $queryProvider->getSubscriptions();
                if (empty($subscriptions)) {
                    return [
                        'dummySubscription' => [
                            'type' => Type::string(),
                            'description' => 'A placeholder query used by thecodingmachine/graphqlite when there are no declared subscriptions.',
                            'resolve' => static function () {
                                return 'This is a placeholder subscription. Please create a subscription using the "Subscription" attribute.';
                            },
                        ],
                    ];
                }

                return $subscriptions;
            },
        ], static fn (string $name) => $lazyQueryProvider?->findSubscription($name));

        $config->setQuery($query);
        $config->setMutation($mutation);
        $config->setSubscription($subscription);

        $config->setTypes(static function () use ($recursiveTypeMapper) {
            return $recursiveTypeMapper->getOutputTypes();
        });

        $isRootBuilt = false;
        $config->setTypeLoader(static function (string $name) use ($query, $mutation, $subscription, $rootTypeMapper, &$isRootBuilt) {
            // We need to find a type FROM a GraphQL type name
            if ($name === 'Query') {
                return $query;
            }
            if ($name === 'Mutation') {
                return $mutation;
            }

            if ($name === 'Subscription') {
                return $subscription;
            }

            try {
                return $rootTypeMapper->mapNameToType($name);
            } catch (TypeNotFoundException $exception) {
                if ($isRootBuilt) {
                    throw $exception;
                }
            }

            // Unions and generated interfaces have no name to look up until a field that returns them is built.
            $isRootBuilt = true;
            foreach ([$query, $mutation, $subscription] as $rootType) {
                $rootType->getFields();
            }

            return $rootTypeMapper->mapNameToType($name);
        });

        // Register custom directives so they show up in introspection and SDL. webonyx drops its
        // standard directives once this list is set, so include them too: whatever the config
        // already had, or webonyx's defaults.
        if ($directives !== []) {
            $config->setDirectives([
                ...($config->getDirectives() ?? Directive::builtInDirectives()),
                ...$directives,
            ]);
        }

        $typeResolver->registerSchema($this);

        parent::__construct($config);
    }
}

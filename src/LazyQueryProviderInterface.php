<?php

declare(strict_types=1);

namespace TheCodingMachine\GraphQLite;

use GraphQL\Type\Definition\FieldDefinition;

/**
 * A query provider that can build one root field without building the others
 *
 * Each method returns null when it has no such field, or cannot tell without building them all: the name is unknown,
 * declared twice, or a field middleware hid or renamed the field. The complete list is then built
 * ({@see QueryProviderInterface::getQueries()} and its siblings), which stays the authority on what the schema holds.
 *
 * @unstable See https://graphqlite.thecodingmachine.io/docs/semver.html
 */
interface LazyQueryProviderInterface extends QueryProviderInterface
{
    public function findQuery(string $name): FieldDefinition|null;

    public function findMutation(string $name): FieldDefinition|null;

    public function findSubscription(string $name): FieldDefinition|null;
}

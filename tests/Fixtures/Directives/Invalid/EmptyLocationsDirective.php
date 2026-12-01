<?php

declare(strict_types=1);

namespace TheCodingMachine\GraphQLite\Tests\Fixtures\Directives\Invalid;

use Attribute;
use TheCodingMachine\GraphQLite\Directives\DirectiveDefinition;
use TheCodingMachine\GraphQLite\Directives\TypeSystemDirective;

/** Implements no family interface and declares no location; rejected by the no-location check. */
#[Attribute(Attribute::TARGET_CLASS)]
final class EmptyLocationsDirective implements TypeSystemDirective
{
    public static function definition(): DirectiveDefinition
    {
        return new DirectiveDefinition(
            name: 'emptyLocations',
            locations: [],
        );
    }
}

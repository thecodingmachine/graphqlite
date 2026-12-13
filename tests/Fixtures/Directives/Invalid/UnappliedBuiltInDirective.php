<?php

declare(strict_types=1);

namespace TheCodingMachine\GraphQLite\Tests\Fixtures\Directives\Invalid;

use Attribute;
use TheCodingMachine\GraphQLite\Directives\DirectiveDefinition;
use TheCodingMachine\GraphQLite\Directives\DirectiveLocation;
use TheCodingMachine\GraphQLite\Directives\TypeSystemDirective;

/** `builtIn: true` `@deprecated` declaring only ARGUMENT_DEFINITION, a location GraphQLite doesn't apply; rejected. */
#[Attribute(Attribute::TARGET_CLASS_CONSTANT)]
final class UnappliedBuiltInDirective implements TypeSystemDirective
{
    public static function definition(): DirectiveDefinition
    {
        return new DirectiveDefinition(
            name: 'deprecated',
            locations: [DirectiveLocation::ARGUMENT_DEFINITION],
            builtIn: true,
        );
    }
}

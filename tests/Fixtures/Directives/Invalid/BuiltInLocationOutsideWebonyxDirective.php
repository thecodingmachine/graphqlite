<?php

declare(strict_types=1);

namespace TheCodingMachine\GraphQLite\Tests\Fixtures\Directives\Invalid;

use Attribute;
use TheCodingMachine\GraphQLite\Directives\DirectiveDefinition;
use TheCodingMachine\GraphQLite\Directives\DirectiveLocation;
use TheCodingMachine\GraphQLite\Directives\InputObjectTypeDirective;
use TheCodingMachine\GraphQLite\Directives\ObjectTypeDirective;

/** `builtIn: true` `@oneOf` adding OBJECT, which webonyx's `@oneOf` doesn't allow; rejected. */
#[Attribute(Attribute::TARGET_CLASS)]
final class BuiltInLocationOutsideWebonyxDirective implements InputObjectTypeDirective, ObjectTypeDirective
{
    public static function definition(): DirectiveDefinition
    {
        return new DirectiveDefinition(
            name: 'oneOf',
            locations: [DirectiveLocation::INPUT_OBJECT, DirectiveLocation::OBJECT],
            builtIn: true,
        );
    }
}

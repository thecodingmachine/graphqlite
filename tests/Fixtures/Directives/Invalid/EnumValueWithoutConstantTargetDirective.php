<?php

declare(strict_types=1);

namespace TheCodingMachine\GraphQLite\Tests\Fixtures\Directives\Invalid;

use Attribute;
use TheCodingMachine\GraphQLite\Directives\DirectiveDefinition;
use TheCodingMachine\GraphQLite\Directives\DirectiveLocation;
use TheCodingMachine\GraphQLite\Directives\EnumValueDirective;

/** Declares ENUM_VALUE but its attribute can't target class constants, so it could never sit on a case. */
#[Attribute(Attribute::TARGET_CLASS)]
final class EnumValueWithoutConstantTargetDirective implements EnumValueDirective
{
    public static function definition(): DirectiveDefinition
    {
        return new DirectiveDefinition(
            name: 'enumValueWithoutConstantTarget',
            locations: [DirectiveLocation::ENUM_VALUE],
        );
    }
}

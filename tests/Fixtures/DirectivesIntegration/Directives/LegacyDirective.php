<?php

declare(strict_types=1);

namespace TheCodingMachine\GraphQLite\Tests\Fixtures\DirectivesIntegration\Directives;

use Attribute;
use TheCodingMachine\GraphQLite\Directives\DirectiveDefinition;
use TheCodingMachine\GraphQLite\Directives\DirectiveLocation;
use TheCodingMachine\GraphQLite\Directives\EnumValueDirective;

#[Attribute(Attribute::TARGET_CLASS_CONSTANT)]
final class LegacyDirective implements EnumValueDirective
{
    public static function definition(): DirectiveDefinition
    {
        return new DirectiveDefinition(
            name: 'legacy',
            locations: [DirectiveLocation::ENUM_VALUE],
        );
    }
}

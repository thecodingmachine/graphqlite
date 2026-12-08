<?php

declare(strict_types=1);

namespace TheCodingMachine\GraphQLite\Tests\Fixtures\DirectivesIntegration\Directives;

use Attribute;
use TheCodingMachine\GraphQLite\Directives\DirectiveDefinition;
use TheCodingMachine\GraphQLite\Directives\DirectiveLocation;
use TheCodingMachine\GraphQLite\Directives\EnumTypeDirective;

#[Attribute(Attribute::TARGET_CLASS)]
final class PaletteDirective implements EnumTypeDirective
{
    public function __construct(public readonly string $name)
    {
    }

    public static function definition(): DirectiveDefinition
    {
        return new DirectiveDefinition(
            name: 'palette',
            locations: [DirectiveLocation::ENUM],
        );
    }
}

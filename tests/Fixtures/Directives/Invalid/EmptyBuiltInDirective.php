<?php

declare(strict_types=1);

namespace TheCodingMachine\GraphQLite\Tests\Fixtures\Directives\Invalid;

use Attribute;
use TheCodingMachine\GraphQLite\Directives\DirectiveDefinition;
use TheCodingMachine\GraphQLite\Directives\TypeSystemDirective;

/** `builtIn: true` `@skip` declaring no location; rejected by the no-location check. */
#[Attribute(Attribute::TARGET_METHOD)]
final class EmptyBuiltInDirective implements TypeSystemDirective
{
    public static function definition(): DirectiveDefinition
    {
        return new DirectiveDefinition(
            name: 'skip',
            locations: [],
            builtIn: true,
        );
    }
}

<?php

declare(strict_types=1);

namespace TheCodingMachine\GraphQLite\Tests\Fixtures\Directives\Invalid;

use Attribute;
use stdClass;
use TheCodingMachine\GraphQLite\Directives\DirectiveDefinition;
use TheCodingMachine\GraphQLite\Directives\DirectiveLocation;
use TheCodingMachine\GraphQLite\Directives\FieldDirective;

/** Non-scalar constructor arg; rejected by the resolver. */
#[Attribute(Attribute::TARGET_METHOD | Attribute::TARGET_PROPERTY)]
final class UnsupportedArgumentTypeDirective implements FieldDirective
{
    public function __construct(public readonly stdClass $thing)
    {
    }

    public static function definition(): DirectiveDefinition
    {
        return new DirectiveDefinition(
            name: 'unsupportedArg',
            locations: [DirectiveLocation::FIELD_DEFINITION],
        );
    }
}

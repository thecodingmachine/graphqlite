<?php

declare(strict_types=1);

namespace TheCodingMachine\GraphQLite\Tests\Fixtures\DirectivesSwappingEnumCase\Directives;

use Attribute;
use TheCodingMachine\GraphQLite\Directives\BehavioralEnumValueDirective;
use TheCodingMachine\GraphQLite\Directives\DirectiveDefinition;
use TheCodingMachine\GraphQLite\Directives\DirectiveLocation;
use TheCodingMachine\GraphQLite\Types\ExposedEnumCase;
use TheCodingMachine\GraphQLite\Tests\Fixtures\DirectivesSwappingEnumCase\Models\Coin;

/** Misbehaves: returns a different case, which the mapper must refuse. */
#[Attribute(Attribute::TARGET_CLASS_CONSTANT)]
final class SwapCaseDirective implements BehavioralEnumValueDirective
{
    public static function definition(): DirectiveDefinition
    {
        return new DirectiveDefinition(
            name: 'swapCase',
            locations: [DirectiveLocation::ENUM_VALUE],
        );
    }

    public function applyToEnumValue(ExposedEnumCase $value): ExposedEnumCase
    {
        return new ExposedEnumCase(Coin::Tails, $value->description, $value->deprecationReason);
    }
}

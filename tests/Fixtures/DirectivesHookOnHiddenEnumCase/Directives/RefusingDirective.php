<?php

declare(strict_types=1);

namespace TheCodingMachine\GraphQLite\Tests\Fixtures\DirectivesHookOnHiddenEnumCase\Directives;

use Attribute;
use LogicException;
use TheCodingMachine\GraphQLite\Directives\BehavioralEnumValueDirective;
use TheCodingMachine\GraphQLite\Directives\DirectiveDefinition;
use TheCodingMachine\GraphQLite\Directives\DirectiveLocation;
use TheCodingMachine\GraphQLite\Types\ExposedEnumCase;

/** Its hook throws, so a schema that builds proves the hook never ran. */
#[Attribute(Attribute::TARGET_CLASS_CONSTANT)]
final class RefusingDirective implements BehavioralEnumValueDirective
{
    public static function definition(): DirectiveDefinition
    {
        return new DirectiveDefinition(
            name: 'refusing',
            locations: [DirectiveLocation::ENUM_VALUE],
        );
    }

    public function applyToEnumValue(ExposedEnumCase $value): ExposedEnumCase
    {
        throw new LogicException('applyToEnumValue() ran for ' . $value->case->name . '.');
    }
}

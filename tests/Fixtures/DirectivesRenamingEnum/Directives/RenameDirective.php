<?php

declare(strict_types=1);

namespace TheCodingMachine\GraphQLite\Tests\Fixtures\DirectivesRenamingEnum\Directives;

use Attribute;
use TheCodingMachine\GraphQLite\Directives\BehavioralEnumTypeDirective;
use TheCodingMachine\GraphQLite\Directives\DirectiveDefinition;
use TheCodingMachine\GraphQLite\Directives\DirectiveLocation;
use TheCodingMachine\GraphQLite\Types\EnumType;

/** Misbehaves: renames the enum type, which the mapper must refuse. */
#[Attribute(Attribute::TARGET_CLASS)]
final class RenameDirective implements BehavioralEnumTypeDirective
{
    public static function definition(): DirectiveDefinition
    {
        return new DirectiveDefinition(
            name: 'rename',
            locations: [DirectiveLocation::ENUM],
        );
    }

    public function applyToEnumType(EnumType $type): EnumType
    {
        $type->name = 'Renamed';

        return $type;
    }
}

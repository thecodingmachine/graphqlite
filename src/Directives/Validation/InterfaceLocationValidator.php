<?php

declare(strict_types=1);

namespace TheCodingMachine\GraphQLite\Directives\Validation;

use GraphQL\Type\Definition\Directive as WebonyxDirective;
use ReflectionClass;
use TheCodingMachine\GraphQLite\Directives\DirectiveDefinition;
use TheCodingMachine\GraphQLite\Directives\DirectiveLocation;
use TheCodingMachine\GraphQLite\Directives\EnumTypeDirective;
use TheCodingMachine\GraphQLite\Directives\EnumValueDirective;
use TheCodingMachine\GraphQLite\Directives\Exceptions\InvalidDirectiveException;
use TheCodingMachine\GraphQLite\Directives\FieldDirective;
use TheCodingMachine\GraphQLite\Directives\InputFieldDirective;
use TheCodingMachine\GraphQLite\Directives\InputObjectTypeDirective;
use TheCodingMachine\GraphQLite\Directives\ObjectTypeDirective;
use TheCodingMachine\GraphQLite\Directives\TypeSystemDirective;

use function array_filter;
use function array_keys;
use function array_map;
use function array_values;
use function count;
use function in_array;

/**
 * Checks a directive's family interfaces and declared locations agree (FieldDirective and
 * FIELD_DEFINITION imply each other, likewise for the input-field, object, input-object, enum and
 * enum-value families).
 *
 * Those six are the only locations GraphQLite applies a directive on, so a directive must declare at
 * least one of them. A custom directive declares nothing else. A `builtIn: true` directive must name
 * a directive webonyx defines and may also list that definition's other locations, since webonyx
 * publishes the definition and GraphQLite publishes none.
 *
 * @internal
 */
final class InterfaceLocationValidator
{
    private const FAMILY_LOCATIONS = [
        FieldDirective::class => DirectiveLocation::FIELD_DEFINITION,
        InputFieldDirective::class => DirectiveLocation::INPUT_FIELD_DEFINITION,
        ObjectTypeDirective::class => DirectiveLocation::OBJECT,
        InputObjectTypeDirective::class => DirectiveLocation::INPUT_OBJECT,
        EnumTypeDirective::class => DirectiveLocation::ENUM,
        EnumValueDirective::class => DirectiveLocation::ENUM_VALUE,
    ];

    /** @param ReflectionClass<TypeSystemDirective> $reflection */
    public static function validate(string $directiveClass, DirectiveDefinition $definition, ReflectionClass $reflection): void
    {
        $locations = $definition->locations;

        foreach (self::FAMILY_LOCATIONS as $interface => $expectedLocation) {
            $implements = $reflection->implementsInterface($interface);
            $declaresLocation = in_array($expectedLocation, $locations, true);

            if ($implements && ! $declaresLocation) {
                throw InvalidDirectiveException::interfaceWithoutMatchingLocation($directiveClass, $interface, $locations);
            }

            if (! $implements && $declaresLocation) {
                throw InvalidDirectiveException::locationWithoutMatchingInterface($directiveClass, $expectedLocation, $interface);
            }
        }

        if ($definition->builtIn) {
            self::assertWebonyxDefinitionCovers($directiveClass, $definition);
        }

        $supportedLocations = array_values(self::FAMILY_LOCATIONS);

        if ($locations === []) {
            throw InvalidDirectiveException::noLocations($directiveClass, $supportedLocations);
        }

        $unsupportedLocations = array_values(array_filter(
            $locations,
            static fn (DirectiveLocation $location): bool => ! in_array($location, $supportedLocations, true),
        ));

        if ($unsupportedLocations === []) {
            return;
        }

        if ($definition->builtIn && count($unsupportedLocations) < count($locations)) {
            return;
        }

        throw InvalidDirectiveException::unsupportedLocations($directiveClass, $unsupportedLocations, $supportedLocations);
    }

    private static function assertWebonyxDefinitionCovers(string $directiveClass, DirectiveDefinition $definition): void
    {
        $webonyxDirectives = WebonyxDirective::builtInDirectives();
        $webonyxDirective = $webonyxDirectives[$definition->name] ?? null;

        if ($webonyxDirective === null) {
            throw InvalidDirectiveException::unknownBuiltIn($directiveClass, $definition->name, array_keys($webonyxDirectives));
        }

        $webonyxLocations = array_values(array_map(
            static fn (string $location): DirectiveLocation => DirectiveLocation::from($location),
            $webonyxDirective->locations,
        ));

        $undefinedLocations = array_values(array_filter(
            $definition->locations,
            static fn (DirectiveLocation $location): bool => ! in_array($location, $webonyxLocations, true),
        ));

        if ($undefinedLocations !== []) {
            throw InvalidDirectiveException::locationsOutsideBuiltIn($directiveClass, $definition->name, $undefinedLocations, $webonyxLocations);
        }
    }
}

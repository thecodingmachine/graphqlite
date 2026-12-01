<?php

declare(strict_types=1);

namespace TheCodingMachine\GraphQLite\Directives\Validation;

use ReflectionClass;
use TheCodingMachine\GraphQLite\Directives\DirectiveDefinition;
use TheCodingMachine\GraphQLite\Directives\DirectiveLocation;
use TheCodingMachine\GraphQLite\Directives\Exceptions\InvalidDirectiveException;
use TheCodingMachine\GraphQLite\Directives\FieldDirective;
use TheCodingMachine\GraphQLite\Directives\InputFieldDirective;
use TheCodingMachine\GraphQLite\Directives\InputObjectTypeDirective;
use TheCodingMachine\GraphQLite\Directives\ObjectTypeDirective;
use TheCodingMachine\GraphQLite\Directives\TypeSystemDirective;

use function array_filter;
use function array_values;
use function in_array;

/**
 * Checks a directive's family interfaces and declared locations agree (FieldDirective and
 * FIELD_DEFINITION imply each other, likewise for the input-field, object and input-object families).
 *
 * Those four are the only locations GraphQLite applies a directive on, so a custom directive must
 * declare at least one of them and nothing else. A `builtIn: true` directive is exempt: its schema
 * definition is webonyx's, so the locations it lists publish nothing.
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
            return;
        }

        $supportedLocations = array_values(self::FAMILY_LOCATIONS);

        if ($locations === []) {
            throw InvalidDirectiveException::noLocations($directiveClass, $supportedLocations);
        }

        $unsupportedLocations = array_values(array_filter(
            $locations,
            static fn (DirectiveLocation $location): bool => ! in_array($location, $supportedLocations, true),
        ));

        if ($unsupportedLocations !== []) {
            throw InvalidDirectiveException::unsupportedLocations($directiveClass, $unsupportedLocations, $supportedLocations);
        }
    }
}

<?php

declare(strict_types=1);

namespace TheCodingMachine\GraphQLite\Directives\Exceptions;

use TheCodingMachine\GraphQLite\Directives\DirectiveLocation;
use TheCodingMachine\GraphQLite\GraphQLRuntimeException;

use function array_filter;
use function array_map;
use function array_values;
use function implode;
use function sprintf;

/**
 * Thrown at schema build time when a directive declaration is invalid, or when a directive is
 * applied somewhere it isn't allowed: e.g. a bad PHP target, a location GraphQLite cannot apply, an
 * unsupported argument type, a name clash, or `#[OneOf]` on a `#[Type]`.
 */
final class InvalidDirectiveException extends GraphQLRuntimeException
{
    /**
     * A directive was applied at a location it doesn't declare — e.g. `#[OneOf]` on a `#[Type]`.
     *
     * @param list<DirectiveLocation> $declaredLocations
     */
    public static function notUsableAtLocation(string $directiveClass, DirectiveLocation $attempted, array $declaredLocations): self
    {
        $declared = self::locationList($declaredLocations);

        return new self(sprintf(
            'Directive "%s" cannot be used on %s; it is declared for %s.',
            $directiveClass,
            $attempted->value,
            $declared === '' ? 'no locations' : $declared,
        ));
    }

    public static function phpTargetMissingForLocation(string $directiveClass, DirectiveLocation $location, string $requiredTarget): self
    {
        return new self(sprintf(
            'Directive "%s" declares location %s but its PHP #[Attribute(...)] target does not include %s. ' .
            'Add the missing target to make the directive usable.',
            $directiveClass,
            $location->value,
            $requiredTarget,
        ));
    }

    /** @param list<DirectiveLocation> $locations */
    public static function interfaceWithoutMatchingLocation(string $directiveClass, string $interface, array $locations): self
    {
        return new self(sprintf(
            'Directive "%s" implements %s but its declared locations [%s] do not include the corresponding GraphQL location. ' .
            'Either remove the interface or add the location to DirectiveDefinition::$locations.',
            $directiveClass,
            $interface,
            self::locationList($locations),
        ));
    }

    public static function locationWithoutMatchingInterface(string $directiveClass, DirectiveLocation $location, string $expectedInterface): self
    {
        return new self(sprintf(
            'Directive "%s" declares location %s but does not implement %s. ' .
            'Either remove the location or implement the corresponding interface.',
            $directiveClass,
            $location->value,
            $expectedInterface,
        ));
    }

    /** @param list<DirectiveLocation> $supportedLocations */
    public static function noLocations(string $directiveClass, array $supportedLocations): self
    {
        return new self(sprintf(
            'Directive "%s" declares no locations, so it could never be applied. ' .
            'Add at least one of %s to DirectiveDefinition::$locations.',
            $directiveClass,
            self::locationList($supportedLocations),
        ));
    }

    /**
     * A custom directive declared a location GraphQLite has no way to apply it on.
     *
     * @param list<DirectiveLocation> $unsupportedLocations
     * @param list<DirectiveLocation> $supportedLocations
     */
    public static function unsupportedLocations(string $directiveClass, array $unsupportedLocations, array $supportedLocations): self
    {
        $executableLocations = array_filter(
            $unsupportedLocations,
            static fn (DirectiveLocation $location): bool => $location->isExecutable(),
        );

        return new self(sprintf(
            'Directive "%s" declares %s, which GraphQLite cannot apply; the supported locations are %s.%s ' .
            'Remove the unsupported locations from DirectiveDefinition::$locations.',
            $directiveClass,
            self::locationList($unsupportedLocations),
            self::locationList($supportedLocations),
            $executableLocations === []
                ? ''
                : ' Executable locations (' . self::locationList(array_values($executableLocations)) . ') are used by clients in queries and cannot be defined.',
        ));
    }

    /** @param list<string> $builtInNames */
    public static function unknownBuiltIn(string $directiveClass, string $name, array $builtInNames): self
    {
        return new self(sprintf(
            'Directive "%s" sets builtIn: true, but webonyx/graphql-php defines no "@%s" directive (it defines @%s). ' .
            'Remove builtIn: true to declare a custom directive.',
            $directiveClass,
            $name,
            implode(', @', $builtInNames),
        ));
    }

    /**
     * A `builtIn: true` directive declared a location that webonyx's definition of it doesn't list.
     *
     * @param list<DirectiveLocation> $undefinedLocations
     * @param list<DirectiveLocation> $webonyxLocations
     */
    public static function locationsOutsideBuiltIn(string $directiveClass, string $name, array $undefinedLocations, array $webonyxLocations): self
    {
        return new self(sprintf(
            'Directive "%s" declares %s, but webonyx/graphql-php defines "@%s" only on %s. ' .
            'Remove the other locations from DirectiveDefinition::$locations.',
            $directiveClass,
            self::locationList($undefinedLocations),
            $name,
            self::locationList($webonyxLocations),
        ));
    }

    public static function notAttribute(string $directiveClass): self
    {
        return new self(sprintf(
            'Directive "%s" must declare a #[Attribute(...)] declaration so it can be applied to PHP code.',
            $directiveClass,
        ));
    }

    public static function unsupportedArgumentType(string $directiveClass, string $parameterName, string $reason): self
    {
        return new self(sprintf(
            'Directive "%s" constructor parameter "$%s" cannot be mapped to a GraphQL input type: %s. ' .
            'Supported types are string, int, float and bool (optionally nullable).',
            $directiveClass,
            $parameterName,
            $reason,
        ));
    }

    public static function duplicateName(string $name, string $existingClass, string $newClass): self
    {
        return new self(sprintf(
            'Two directives declare the GraphQL name "@%s": %s and %s. Directive names must be unique.',
            $name,
            $existingClass,
            $newClass,
        ));
    }

    public static function reservedName(string $name, string $directiveClass): self
    {
        return new self(sprintf(
            'Directive "%s" declares the name "@%s", which is reserved for a built-in directive. Pick a different name, or set builtIn: true on its definition to intentionally override the built-in.',
            $directiveClass,
            $name,
        ));
    }

    /** The name of a webonyx directive GraphQLite has no location to apply, so it can't be overridden either. */
    public static function reservedWebonyxName(string $name, string $directiveClass): self
    {
        return new self(sprintf(
            'Directive "%s" declares the name "@%s", which is reserved for a webonyx/graphql-php built-in directive. Pick a different name.',
            $directiveClass,
            $name,
        ));
    }

    /** Renaming would desync the enum mapper's caches; `#[Type(name:)]` is the way to name an enum. */
    public static function renamedEnumType(string $directiveClass, string $originalName, string $newName): self
    {
        return new self(sprintf(
            'Directive "%s" renamed enum type "%s" to "%s" in applyToEnumType(). Enum directives cannot rename the type; use #[Type(name: ...)] instead.',
            $directiveClass,
            $originalName,
            $newName,
        ));
    }

    public static function changedEnumCase(string $directiveClass, string $originalCase, string $returnedCase): self
    {
        return new self(sprintf(
            'Directive "%s" returned case %s from applyToEnumValue() for case %s. Return the same case, changed only through withDescription() or withDeprecationReason().',
            $directiveClass,
            $returnedCase,
            $originalCase,
        ));
    }

    /** @param list<DirectiveLocation> $locations */
    private static function locationList(array $locations): string
    {
        return implode(', ', array_map(static fn (DirectiveLocation $location) => $location->value, $locations));
    }
}

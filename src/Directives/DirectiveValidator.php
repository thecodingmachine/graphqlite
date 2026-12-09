<?php

declare(strict_types=1);

namespace TheCodingMachine\GraphQLite\Directives;

use Attribute;
use ReflectionClass;
use ReflectionClassConstant;
use TheCodingMachine\GraphQLite\Directives\Exceptions\InvalidDirectiveException;
use TheCodingMachine\GraphQLite\Directives\Validation\AttributeTargetValidator;
use TheCodingMachine\GraphQLite\Directives\Validation\InterfaceLocationValidator;

use function in_array;
use function is_a;

/**
 * Validates a directive at discovery time ({@see self::validate()}, delegating location and target
 * checks) and its placement at apply time ({@see self::assertDirectivesUsableAt()}).
 *
 * @internal
 */
final class DirectiveValidator
{
    /** @param class-string<TypeSystemDirective> $directiveClass */
    public static function validate(string $directiveClass, DirectiveDefinition $definition): void
    {
        $reflection = new ReflectionClass($directiveClass);

        if ($reflection->getAttributes(Attribute::class) === []) {
            throw InvalidDirectiveException::notAttribute($directiveClass);
        }

        InterfaceLocationValidator::validate($directiveClass, $definition, $reflection);
        AttributeTargetValidator::validate($directiveClass, $definition, DirectiveReflection::attributeFlags($reflection));
    }

    /**
     * @param ReflectionClass<T>|ReflectionClassConstant $reflector
     *
     * @template T of object
     */
    public static function assertDirectivesUsableAt(ReflectionClass|ReflectionClassConstant $reflector, DirectiveLocation $location): void
    {
        foreach ($reflector->getAttributes() as $attribute) {
            $directiveClass = $attribute->getName();
            if (! is_a($directiveClass, TypeSystemDirective::class, true)) {
                continue;
            }

            $locations = $directiveClass::definition()->locations;
            if (in_array($location, $locations, true)) {
                continue;
            }

            throw InvalidDirectiveException::notUsableAtLocation($directiveClass, $location, $locations);
        }
    }
}

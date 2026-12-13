<?php

declare(strict_types=1);

namespace TheCodingMachine\GraphQLite\Tests\Directives;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use TheCodingMachine\GraphQLite\Directives\DirectiveValidator;
use TheCodingMachine\GraphQLite\Directives\Exceptions\InvalidDirectiveException;
use TheCodingMachine\GraphQLite\Directives\TypeSystemDirective;
use TheCodingMachine\GraphQLite\Tests\Fixtures\Directives\Invalid\BuiltInLocationOutsideWebonyxDirective;
use TheCodingMachine\GraphQLite\Tests\Fixtures\Directives\Invalid\EmptyBuiltInDirective;
use TheCodingMachine\GraphQLite\Tests\Fixtures\Directives\Invalid\EmptyLocationsDirective;
use TheCodingMachine\GraphQLite\Tests\Fixtures\Directives\Invalid\ExecutableLocationDirective;
use TheCodingMachine\GraphQLite\Tests\Fixtures\Directives\Invalid\FieldAndUnwiredLocationDirective;
use TheCodingMachine\GraphQLite\Tests\Fixtures\Directives\Invalid\InterfaceWithoutLocationDirective;
use TheCodingMachine\GraphQLite\Tests\Fixtures\Directives\Invalid\MissingPhpTargetDirective;
use TheCodingMachine\GraphQLite\Tests\Fixtures\Directives\Invalid\UnappliedBuiltInDirective;
use TheCodingMachine\GraphQLite\Tests\Fixtures\Directives\Invalid\EnumValueWithoutConstantTargetDirective;
use TheCodingMachine\GraphQLite\Tests\Fixtures\Directives\Invalid\UnknownBuiltInDirective;
use TheCodingMachine\GraphQLite\Tests\Fixtures\Directives\Invalid\UnwiredLocationDirective;
use TheCodingMachine\GraphQLite\Tests\Fixtures\Directives\SpecLocationsDeprecatedOverride;

final class DirectiveValidatorTest extends TestCase
{
    public function testRejectsDirectiveMissingRequiredPhpTarget(): void
    {
        $this->expectException(InvalidDirectiveException::class);
        $this->expectExceptionMessageMatches('/TARGET_METHOD/');

        DirectiveValidator::validate(MissingPhpTargetDirective::class, MissingPhpTargetDirective::definition());
    }

    public function testRejectsEnumValueDirectiveThatCannotTargetClassConstants(): void
    {
        $this->expectException(InvalidDirectiveException::class);
        $this->expectExceptionMessageMatches('/TARGET_CLASS_CONSTANT/');

        DirectiveValidator::validate(EnumValueWithoutConstantTargetDirective::class, EnumValueWithoutConstantTargetDirective::definition());
    }

    public function testRejectsInterfaceWithoutMatchingLocation(): void
    {
        $this->expectException(InvalidDirectiveException::class);
        $this->expectExceptionMessageMatches('/FieldDirective/');

        DirectiveValidator::validate(InterfaceWithoutLocationDirective::class, InterfaceWithoutLocationDirective::definition());
    }

    /** @return iterable<string, array{class-string<TypeSystemDirective>, string}> */
    public static function unsupportedLocationProvider(): iterable
    {
        yield 'executable location' => [
            ExecutableLocationDirective::class,
            '/declares FIELD, which GraphQLite cannot apply; the supported locations are FIELD_DEFINITION, INPUT_FIELD_DEFINITION, OBJECT, INPUT_OBJECT, ENUM, ENUM_VALUE\. Executable locations \(FIELD\)/',
        ];
        yield 'unwired type-system location' => [
            UnwiredLocationDirective::class,
            '/UnwiredLocationDirective" declares UNION, which GraphQLite cannot apply/',
        ];
        yield 'family interface plus an unwired location' => [
            FieldAndUnwiredLocationDirective::class,
            '/FieldAndUnwiredLocationDirective" declares UNION, which GraphQLite cannot apply/',
        ];
        yield 'no location' => [
            EmptyLocationsDirective::class,
            '/EmptyLocationsDirective" declares no locations.*FIELD_DEFINITION, INPUT_FIELD_DEFINITION, OBJECT, INPUT_OBJECT/',
        ];
    }

    /** @param class-string<TypeSystemDirective> $directiveClass */
    #[DataProvider('unsupportedLocationProvider')]
    public function testRejectsLocationsGraphQLiteCannotApply(string $directiveClass, string $message): void
    {
        $this->expectException(InvalidDirectiveException::class);
        $this->expectExceptionMessageMatches($message);

        DirectiveValidator::validate($directiveClass, $directiveClass::definition());
    }

    public function testUnwiredTypeSystemLocationIsNotFlaggedExecutable(): void
    {
        try {
            DirectiveValidator::validate(UnwiredLocationDirective::class, UnwiredLocationDirective::definition());
            $this->fail('Expected an InvalidDirectiveException.');
        } catch (InvalidDirectiveException $exception) {
            $this->assertStringNotContainsString('Executable', $exception->getMessage());
        }
    }

    public function testBuiltInOverrideMayListLocationsGraphQLiteDoesNotApply(): void
    {
        // webonyx owns the definition of a builtIn: true directive, so its extra locations publish nothing.
        DirectiveValidator::validate(SpecLocationsDeprecatedOverride::class, SpecLocationsDeprecatedOverride::definition());

        $this->addToAssertionCount(1);
    }

    /** @return iterable<string, array{class-string<TypeSystemDirective>, string}> */
    public static function invalidBuiltInProvider(): iterable
    {
        yield 'name webonyx does not define' => [
            UnknownBuiltInDirective::class,
            '/sets builtIn: true, but webonyx\/graphql-php defines no "@widgetTag" directive \(it defines @include, @skip, @deprecated, @specifiedBy, @oneOf\)/',
        ];
        yield 'location outside the webonyx definition' => [
            BuiltInLocationOutsideWebonyxDirective::class,
            '/declares OBJECT, but webonyx\/graphql-php defines "@oneOf" only on INPUT_OBJECT\./',
        ];
        yield 'no location' => [
            EmptyBuiltInDirective::class,
            '/EmptyBuiltInDirective" declares no locations/',
        ];
        yield 'only locations GraphQLite cannot apply' => [
            UnappliedBuiltInDirective::class,
            '/UnappliedBuiltInDirective" declares ARGUMENT_DEFINITION, which GraphQLite cannot apply/',
        ];
    }

    /** @param class-string<TypeSystemDirective> $directiveClass */
    #[DataProvider('invalidBuiltInProvider')]
    public function testRejectsBuiltInDirectiveWebonyxDoesNotCover(string $directiveClass, string $message): void
    {
        $this->expectException(InvalidDirectiveException::class);
        $this->expectExceptionMessageMatches($message);

        DirectiveValidator::validate($directiveClass, $directiveClass::definition());
    }
}

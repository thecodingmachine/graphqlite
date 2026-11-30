<?php

declare(strict_types=1);

namespace TheCodingMachine\GraphQLite\Tests\Directives;

use GraphQL\Type\Definition\Directive as WebonyxDirective;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Cache\Psr16Cache;
use TheCodingMachine\GraphQLite\AnnotationReader;
use TheCodingMachine\GraphQLite\Directives\BuiltIn\OneOf;
use TheCodingMachine\GraphQLite\Directives\DirectiveLocation;
use TheCodingMachine\GraphQLite\Directives\DirectiveRegistry;
use TheCodingMachine\GraphQLite\Directives\Discovery\DirectiveClassFinder;
use TheCodingMachine\GraphQLite\Directives\TypeSystemDirective;
use TheCodingMachine\GraphQLite\Discovery\Cache\HardClassFinderComputedCache;
use TheCodingMachine\GraphQLite\Discovery\StaticClassFinder;
use TheCodingMachine\GraphQLite\Tests\Fixtures\Directives\CustomOneOfOverride;

use function array_map;

final class BuiltInDirectivesTest extends TestCase
{
    public function testRegistryAlwaysRegistersBuiltInAttributesEvenWithEmptyClassFinder(): void
    {
        $registry = self::buildRegistry([]);
        $registry->discover();

        $this->assertNotNull($registry->definitionFor(OneOf::class));
    }

    public function testBuiltInDirectivesAreNotEmittedAsCustomDirectives(): void
    {
        $registry = self::buildRegistry([]);
        $registry->discover();

        // @oneOf is a webonyx built-in, not part of the custom list.
        $names = array_map(static fn (WebonyxDirective $d) => $d->name, $registry->webonyxDirectives());

        $this->assertSame([], $names);
        $this->assertFalse($registry->hasAny());
    }

    public function testOneOfDefinitionMarksItselfAsBuiltIn(): void
    {
        $definition = OneOf::definition();

        $this->assertSame('oneOf', $definition->name);
        $this->assertTrue($definition->builtIn);
        $this->assertSame([DirectiveLocation::INPUT_OBJECT], $definition->locations);
    }

    public function testDiscoveryFindingTheBundledBuiltInClassIsIdempotent(): void
    {
        // Discovery finding our own built-in shouldn't double-register.
        $registry = self::buildRegistry([OneOf::class]);
        $registry->discover();

        $this->assertNotNull($registry->definitionFor(OneOf::class));
    }

    public function testUserOverrideOfBuiltInWinsOverBundled(): void
    {
        // User override wins over the bundled OneOf.
        $registry = self::buildRegistry([CustomOneOfOverride::class]);
        $registry->discover();

        $this->assertNotNull($registry->definitionFor(CustomOneOfOverride::class));
        $this->assertNull($registry->definitionFor(OneOf::class));
    }

    /** @param list<class-string<TypeSystemDirective>> $classes */
    private static function buildRegistry(array $classes): DirectiveRegistry
    {
        $finder = new DirectiveClassFinder(
            new StaticClassFinder($classes),
            new HardClassFinderComputedCache(new Psr16Cache(new ArrayAdapter())),
        );

        return new DirectiveRegistry(new AnnotationReader(), $finder);
    }
}

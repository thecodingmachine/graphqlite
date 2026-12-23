<?php

declare(strict_types=1);

namespace TheCodingMachine\GraphQLite\Tests\Fixtures\CustomScalar\Types;

use GraphQL\Type\Definition\InputType;
use GraphQL\Type\Definition\NamedType;
use GraphQL\Type\Definition\OutputType;
use GraphQL\Type\Definition\Type as GraphQLType;
use phpDocumentor\Reflection\DocBlock;
use phpDocumentor\Reflection\Type;
use phpDocumentor\Reflection\Types\Object_;
use ReflectionMethod;
use ReflectionProperty;
use TheCodingMachine\GraphQLite\Mappers\Root\RootTypeMapperFactoryContext;
use TheCodingMachine\GraphQLite\Mappers\Root\RootTypeMapperFactoryInterface;
use TheCodingMachine\GraphQLite\Mappers\Root\RootTypeMapperInterface;
use TheCodingMachine\GraphQLite\Tests\Fixtures\CustomScalar\Models\Color;

use function ltrim;

/** Maps the Color class to the Color scalar */
final class ColorTypeMapperFactory implements RootTypeMapperFactoryInterface
{
    public function __construct(private readonly ColorType $colorType)
    {
    }

    public function create(RootTypeMapperInterface $next, RootTypeMapperFactoryContext $context): RootTypeMapperInterface
    {
        return new class ($next, $this->colorType) implements RootTypeMapperInterface {
            public function __construct(private readonly RootTypeMapperInterface $next, private readonly ColorType $colorType)
            {
            }

            public function toGraphQLOutputType(Type $type, OutputType|null $subType, ReflectionMethod|ReflectionProperty $reflector, DocBlock $docBlockObj): OutputType&GraphQLType
            {
                return $this->isColor($type) ? $this->colorType : $this->next->toGraphQLOutputType($type, $subType, $reflector, $docBlockObj);
            }

            public function toGraphQLInputType(Type $type, InputType|null $subType, string $argumentName, ReflectionMethod|ReflectionProperty $reflector, DocBlock $docBlockObj): InputType&GraphQLType
            {
                return $this->isColor($type) ? $this->colorType : $this->next->toGraphQLInputType($type, $subType, $argumentName, $reflector, $docBlockObj);
            }

            public function mapNameToType(string $typeName): NamedType&GraphQLType
            {
                return $typeName === $this->colorType->name ? $this->colorType : $this->next->mapNameToType($typeName);
            }

            private function isColor(Type $type): bool
            {
                return $type instanceof Object_ && ltrim((string) $type->getFqsen(), '\\') === Color::class;
            }
        };
    }
}

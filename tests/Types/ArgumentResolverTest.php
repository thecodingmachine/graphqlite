<?php

namespace TheCodingMachine\GraphQLite\Tests\Types;

use GraphQL\Type\Definition\InputType;
use GraphQL\Type\Definition\ResolveInfo;
use GraphQL\Type\Definition\Type;
use InvalidArgumentException;
use RuntimeException;
use TheCodingMachine\GraphQLite\Tests\AbstractQueryProvider;
use TheCodingMachine\GraphQLite\Tests\Fixtures\CustomScalar\Models\Color;
use TheCodingMachine\GraphQLite\Tests\Fixtures\CustomScalar\Types\ColorType;
use TheCodingMachine\GraphQLite\Types\ID;

class ArgumentResolverTest extends AbstractQueryProvider
{

    public function testResolveArrayException(): void
    {
        $argumentResolver = $this->getArgumentResolver();

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Expected GraphQL List but value passed is not an array.');
        $argumentResolver->resolve(null, 42, null, $this->createMock(ResolveInfo::class), Type::listOf(Type::string()));
    }

    public function testResolveUnexpectedInputType(): void
    {
        $argumentResolver = $this->getArgumentResolver();

        $this->expectException(RuntimeException::class);
        $argumentResolver->resolve(null, 42, null, $this->createMock(ResolveInfo::class), new class extends Type implements InputType {
            public function toString(): string
            {
                return 'foo';
            }
        });
    }

    public function testResolveLeafReturnsParsedValue(): void
    {
        $argumentResolver = $this->getArgumentResolver();
        $colorType = new ColorType();
        $color = new Color('#ff0000');

        $resolved = $argumentResolver->resolve(null, [$color], null, $this->createMock(ResolveInfo::class), Type::nonNull(Type::listOf(Type::nonNull($colorType))));

        $this->assertSame([$color], $resolved);
        $this->assertSame([], $colorType->parsedValues);
    }

    public function testResolveIdWrapsValue(): void
    {
        $argumentResolver = $this->getArgumentResolver();

        $resolved = $argumentResolver->resolve(null, '42', null, $this->createMock(ResolveInfo::class), Type::id());

        $this->assertInstanceOf(ID::class, $resolved);
        $this->assertSame('42', $resolved->val());
    }
}

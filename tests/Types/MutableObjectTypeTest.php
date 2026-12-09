<?php

namespace TheCodingMachine\GraphQLite\Tests\Types;

use GraphQL\Type\Definition\Type;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use TheCodingMachine\GraphQLite\Types\MutableInterfaceType;
use TheCodingMachine\GraphQLite\Types\MutableObjectType;
use TheCodingMachine\GraphQLite\Types\NoFieldsException;

use function array_keys;

class MutableObjectTypeTest extends TestCase
{
    /**
     * @var MutableObjectType
     */
    private $type;

    public function setUp(): void
    {
        $this->type = new MutableObjectType([
            'name'    => 'TestObject',
            'fields'  => [
                'test'   => Type::string(),
            ],
        ]);
    }

    public function testGetStatus(): void
    {
        $this->assertSame(MutableObjectType::STATUS_PENDING, $this->type->getStatus());
        $this->type->freeze();
        $this->assertSame(MutableObjectType::STATUS_FROZEN, $this->type->getStatus());
    }

    public function testAddFields(): void
    {
        $this->type->addFields(function() {
            return [
                'test'   => Type::int(),
                'test2'   => Type::string(),
            ];
        });
        $this->type->addFields(function() {
            return [
                'test3'   => Type::int(),
            ];
        });
        $this->type->freeze();
        $fields = $this->type->getFields();
        $this->assertCount(3, $fields);
        $this->assertArrayHasKey('test', $fields);
        $this->assertSame(Type::int(), $fields['test']->getType());
    }

    public function testAddedFieldsKeepConfigFields(): void
    {
        $this->type->addFields(static fn () => ['added' => Type::int()]);
        $this->type->freeze();

        $this->assertSame(['test', 'added'], array_keys($this->type->getFields()));
        $this->assertSame(['test', 'added'], $this->type->getFieldNames());
        $this->assertTrue($this->type->hasField('test'));
        $this->assertTrue($this->type->hasField('added'));
        $this->assertSame(Type::string(), $this->type->findField('test')?->getType());
        $this->assertSame(Type::int(), $this->type->findField('added')?->getType());
    }

    public function testInterfaceAddedFieldsKeepConfigFields(): void
    {
        $type = new MutableInterfaceType([
            'name'   => 'TestInterface',
            'fields' => ['test' => Type::string()],
        ]);
        $type->addFields(static fn () => ['added' => Type::int()]);
        $type->freeze();

        $this->assertSame(['test', 'added'], array_keys($type->getFields()));
        $this->assertSame(Type::string(), $type->getField('test')->getType());
        $this->assertSame(Type::int(), $type->getField('added')->getType());
    }

    public function testHasField(): void
    {
        $this->type->freeze();
        $this->assertTrue($this->type->hasField('test'));
    }

    public function testGetField(): void
    {
        $this->type->freeze();
        $this->assertSame(Type::string(), $this->type->getField('test')->getType());
    }

    public function testHasFieldError(): void
    {
        $this->expectException(RuntimeException::class);
        $this->type->hasField('test');
    }

    public function testGetFieldError(): void
    {
        $this->expectException(RuntimeException::class);
        $this->type->getField('test');
    }

    public function testGetFieldsError(): void
    {
        $this->expectException(RuntimeException::class);
        $this->type->getFields();
    }

    public function testAddFieldsError(): void
    {
        $this->type->freeze();
        $this->expectException(RuntimeException::class);
        $this->type->addFields(function() {});
    }

    public function testNoFieldsType(): void
    {
        $type = new MutableObjectType([
            'name'    => 'TestObject',
            'fields'  => [],
        ]);
        $type->freeze();
        $this->expectException(NoFieldsException::class);
        $this->expectExceptionMessage('The GraphQL object type "TestObject" has no fields defined. Please check that some fields are defined (using the @Field annotation). If some fields are defined, please check that at least one is visible to the current user.');
        $type->getFields();
    }
}

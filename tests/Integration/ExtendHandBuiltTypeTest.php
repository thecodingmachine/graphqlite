<?php

declare(strict_types=1);

namespace TheCodingMachine\GraphQLite\Tests\Integration;

use GraphQL\GraphQL;
use GraphQL\Type\Definition\ObjectType;
use GraphQL\Type\Definition\Type;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Cache\Psr16Cache;
use TheCodingMachine\GraphQLite\Containers\BasicAutoWiringContainer;
use TheCodingMachine\GraphQLite\Containers\EmptyContainer;
use TheCodingMachine\GraphQLite\Mappers\StaticTypeMapper;
use TheCodingMachine\GraphQLite\Schema;
use TheCodingMachine\GraphQLite\SchemaFactory;
use TheCodingMachine\GraphQLite\Tests\Fixtures\ExtendHandBuiltType\Models\Gadget;

use function array_column;
use function sort;
use function strtoupper;

/** #[ExtendType] on a hand-built webonyx type registered with StaticTypeMapper. */
final class ExtendHandBuiltTypeTest extends TestCase
{
    private function buildSchema(): Schema
    {
        $factory = new SchemaFactory(new Psr16Cache(new ArrayAdapter()), new BasicAutoWiringContainer(new EmptyContainer()));
        $factory->prodMode();
        $factory->addNamespace('TheCodingMachine\\GraphQLite\\Tests\\Fixtures\\ExtendHandBuiltType');
        $factory->addTypeMapper(new StaticTypeMapper(types: [
            Gadget::class => new ObjectType([
                'name' => 'Gadget',
                'fields' => [
                    'label' => Type::nonNull(Type::string()),
                    'loud' => [
                        'type' => Type::nonNull(Type::string()),
                        'resolve' => static fn (Gadget $gadget): string => strtoupper($gadget->label) . '!',
                    ],
                ],
            ]),
        ]));

        return $factory->createSchema();
    }

    /** @return array<string, mixed> */
    private function query(string $query): array
    {
        $result = GraphQL::executeQuery($this->buildSchema(), $query)->toArray();
        $this->assertArrayNotHasKey('errors', $result);

        return $result['data'];
    }

    public function testExtendedFieldIsQueryable(): void
    {
        $this->assertSame(['shout' => 'LAMP'], $this->query('{ gadget { shout } }')['gadget']);
    }

    public function testExtendedFieldWithArgument(): void
    {
        $this->assertSame(['repeat' => 'lamplamp'], $this->query('{ gadget { repeat(times: 2) } }')['gadget']);
    }

    public function testOriginalAndExtendedFieldsResolveTogether(): void
    {
        $data = $this->query('{ gadget { label loud shout } gadgets { label shout } }');

        $this->assertSame(['label' => 'lamp', 'loud' => 'LAMP!', 'shout' => 'LAMP'], $data['gadget']);
        $this->assertSame([
            ['label' => 'desk', 'shout' => 'DESK'],
            ['label' => 'chair', 'shout' => 'CHAIR'],
        ], $data['gadgets']);
    }

    public function testIntrospectionListsBothSetsOfFields(): void
    {
        $data = $this->query('{ __type(name: "Gadget") { fields { name } } }');

        $names = array_column($data['__type']['fields'], 'name');
        sort($names);
        $this->assertSame(['label', 'loud', 'repeat', 'shout'], $names);
    }

    public function testUnknownFieldIsStillRejected(): void
    {
        $result = GraphQL::executeQuery($this->buildSchema(), '{ gadget { nope } }')->toArray();

        $this->assertSame('Cannot query field "nope" on type "Gadget".', $result['errors'][0]['message']);
    }
}

<?php

declare(strict_types=1);

namespace TheCodingMachine\GraphQLite\Tests\Integration;

use GraphQL\GraphQL;
use GraphQL\Type\Definition\ObjectType;
use GraphQL\Type\Definition\Type;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Cache\Psr16Cache;
use TheCodingMachine\GraphQLite\Containers\BasicAutoWiringContainer;
use TheCodingMachine\GraphQLite\Containers\EmptyContainer;
use TheCodingMachine\GraphQLite\Discovery\StaticClassFinder;
use TheCodingMachine\GraphQLite\Mappers\StaticTypeMapper;
use TheCodingMachine\GraphQLite\Schema;
use TheCodingMachine\GraphQLite\SchemaFactory;
use TheCodingMachine\GraphQLite\Security\VoidAuthenticationService;
use TheCodingMachine\GraphQLite\Security\VoidAuthorizationService;
use TheCodingMachine\GraphQLite\Tests\Fixtures\ExtendUnmappedParentClass\Controllers\VehicleController;
use TheCodingMachine\GraphQLite\Tests\Fixtures\ExtendUnmappedParentClass\Models\Car;
use TheCodingMachine\GraphQLite\Tests\Fixtures\ExtendUnmappedParentClass\Models\Vehicle;
use TheCodingMachine\GraphQLite\Tests\Fixtures\ExtendUnmappedParentClass\Types\CarExtension;
use TheCodingMachine\GraphQLite\Tests\Fixtures\ExtendUnmappedParentClass\Types\MotorVehicleExtension;
use TheCodingMachine\GraphQLite\Types\MutableInterfaceType;
use TheCodingMachine\GraphQLite\Types\MutableObjectType;

use function array_column;
use function sort;

/** #[ExtendType] on a class without a type, seen by the types of its child classes. */
final class ExtendUnmappedParentClassTest extends TestCase
{
    private Psr16Cache $cache;

    protected function setUp(): void
    {
        $this->cache = new Psr16Cache(new ArrayAdapter());
    }

    private function buildFactory(string $fixtures = 'ExtendUnmappedParentClass'): SchemaFactory
    {
        $factory = new SchemaFactory($this->cache, new BasicAutoWiringContainer(new EmptyContainer()));
        $factory->prodMode();
        $factory->addNamespace('TheCodingMachine\\GraphQLite\\Tests\\Fixtures\\' . $fixtures);
        $factory->setAuthenticationService(new VoidAuthenticationService());
        $factory->setAuthorizationService(new VoidAuthorizationService());

        return $factory;
    }

    private function buildSchema(string $fixtures = 'ExtendUnmappedParentClass'): Schema
    {
        return $this->buildFactory($fixtures)->createSchema();
    }

    /** @return array<string, mixed> */
    private function query(Schema $schema, string $query): array
    {
        $result = GraphQL::executeQuery($schema, $query)->toArray();
        $this->assertArrayNotHasKey('errors', $result);

        return $result['data'];
    }

    public function testExtendedFieldIsQueryableOnATypeLoadedByName(): void
    {
        foreach (['cold cache', 'warm cache'] as $message) {
            $this->assertSame(
                ['vehicle' => ['horsepower' => 90, 'wheels' => 4, 'doors' => 5, 'name' => 'vehicle']],
                $this->query($this->buildSchema(), '{ vehicle { ... on Car { horsepower wheels doors name } } }'),
                $message,
            );
        }
    }

    /** @return iterable<string, array{string, string, list<string>}> */
    public static function typesLoadedByName(): iterable
    {
        yield 'child of the extended class' => ['ExtendUnmappedParentClass', 'Car', ['doors', 'horsepower', 'name', 'wheels']];
        yield 'parent of the extended class' => ['ExtendUnmappedParentClass', 'Vehicle', ['name']];
        yield 'non-default type of a class with an input type only' => ['ExtendUnmappedParentClass', 'TrailerSummary', ['axles', 'plate']];
        // Contact also has a default type, extended through its class.
        yield 'non-default type of a class with a default type' => ['Integration', 'ContactOther', ['fullName', 'name', 'phone']];
    }

    /** @param list<string> $expectedFields */
    #[DataProvider('typesLoadedByName')]
    public function testIntrospectionListsExtendedFields(string $fixtures, string $typeName, array $expectedFields): void
    {
        foreach (['cold cache', 'warm cache'] as $message) {
            $data = $this->query($this->buildSchema($fixtures), '{ __type(name: "' . $typeName . '") { fields { name } } }');

            $names = array_column($data['__type']['fields'], 'name');
            sort($names);
            $this->assertSame($expectedFields, $names, $message);
        }
    }

    /** @param class-string<ObjectType> $typeClass */
    #[TestWith([ObjectType::class])]
    #[TestWith([MutableObjectType::class])]
    public function testExtendedFieldsAreQueryableOnAHandBuiltType(string $typeClass): void
    {
        $name = ['type' => Type::string(), 'resolve' => static fn () => 'vehicle'];
        $doors = ['type' => Type::int(), 'resolve' => static fn () => 5];
        $buildSchema = function () use ($typeClass, $name, $doors): Schema {
            $vehicle = new MutableInterfaceType(['name' => 'Vehicle', 'fields' => ['name' => $name], 'resolveType' => static fn () => 'Car']);
            $car = new $typeClass(['name' => 'Car', 'fields' => ['name' => $name, 'doors' => $doors], 'interfaces' => [$vehicle]]);

            return $this->buildFactory()
                ->setFinder(new StaticClassFinder([VehicleController::class, CarExtension::class, MotorVehicleExtension::class]))
                ->addTypeMapper(new StaticTypeMapper([Vehicle::class => $vehicle, Car::class => $car]))
                ->createSchema();
        };
        $typesLoadedByClass = $buildSchema();
        $typesLoadedByClass->getTypeMap();

        foreach (['loaded by name' => $buildSchema(), 'loaded by class' => $typesLoadedByClass] as $message => $schema) {
            $this->assertSame(
                ['vehicle' => ['horsepower' => 90, 'wheels' => 4, 'doors' => 5]],
                $this->query($schema, '{ vehicle { ... on Car { horsepower wheels doors } } }'),
                $message,
            );
        }
    }
}

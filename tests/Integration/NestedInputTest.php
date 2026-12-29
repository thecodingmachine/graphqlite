<?php

declare(strict_types=1);

namespace TheCodingMachine\GraphQLite\Tests\Integration;

use GraphQL\GraphQL;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Cache\Psr16Cache;
use TheCodingMachine\GraphQLite\Containers\BasicAutoWiringContainer;
use TheCodingMachine\GraphQLite\Containers\EmptyContainer;
use TheCodingMachine\GraphQLite\SchemaFactory;
use TheCodingMachine\GraphQLite\Tests\Fixtures\NestedInput\Models\Address;
use TheCodingMachine\GraphQLite\Tests\Fixtures\NestedInput\Models\Parcel;
use TheCodingMachine\GraphQLite\Types\InputTypeValidatorInterface;

/** Input objects nested in another one's constructor and property fields. */
final class NestedInputTest extends TestCase
{
    public function testEachInputIsBuiltOnceAfterAssertValid(): void
    {
        $validator = new class implements InputTypeValidatorInterface {
            /** @var list<string> */
            public array $validated = [];

            public function isEnabled(): bool
            {
                return true;
            }

            public function validate(object $input): void
            {
                $this->validated[] = $input instanceof Address ? $input->city : $input::class;
            }
        };

        $factory = new SchemaFactory(new Psr16Cache(new ArrayAdapter()), new BasicAutoWiringContainer(new EmptyContainer()));
        $factory->prodMode();
        $factory->addNamespace('TheCodingMachine\\GraphQLite\\Tests\\Fixtures\\NestedInput');
        $factory->setInputTypeValidator($validator);
        $schema = $factory->createSchema();
        $schema->assertValid();

        $result = GraphQL::executeQuery(
            $schema,
            '{ route(parcel: { recipient: { city: "Lyon" }, sender: { city: "Paris" } }) }',
        )->toArray();

        $this->assertSame(['data' => ['route' => 'Paris to Lyon']], $result);
        $this->assertSame(['Lyon', 'Paris', Parcel::class], $validator->validated);
    }
}

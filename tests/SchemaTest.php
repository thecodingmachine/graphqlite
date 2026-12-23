<?php

namespace TheCodingMachine\GraphQLite\Tests;

use GraphQL\GraphQL;
use GraphQL\Type\Definition\CustomScalarType;
use GraphQL\Type\Definition\FieldDefinition;
use GraphQL\Type\Definition\Type;
use GraphQL\Type\SchemaConfig;
use TheCodingMachine\GraphQLite\AggregateQueryProvider;
use TheCodingMachine\GraphQLite\Mappers\RecursiveTypeMapperInterface;
use TheCodingMachine\GraphQLite\QueryProviderInterface;
use TheCodingMachine\GraphQLite\Schema;

use function array_diff_key;
use function strtolower;

class SchemaTest extends AbstractQueryProvider
{

    public function testEmptyQuery(): void
    {
        $queryProvider = new class implements QueryProviderInterface {
            public function getQueries(): array
            {
                return [];
            }

            public function getMutations(): array
            {
                return [];
            }

            public function getSubscriptions(): array
            {
                return [];
            }
        };

        $schema = new Schema($queryProvider, $this->getTypeMapper(), $this->getTypeResolver(), $this->getRootTypeMapper());

        $fields = $schema->getQueryType()->getFields();
        $this->assertArrayHasKey('dummyQuery', $fields);
        $resolve = $fields['dummyQuery']->resolveFn;
        $this->assertSame('This is a placeholder query. Please create a query using the "Query" attribute.', $resolve());

        $fields = $schema->getMutationType()->getFields();
        $this->assertArrayHasKey('dummyMutation', $fields);
        $resolve = $fields['dummyMutation']->resolveFn;
        $this->assertSame('This is a placeholder mutation. Please create a mutation using the "Mutation" attribute.', $resolve());

        $fields = $schema->getSubscriptionType()->getFields();
        $this->assertArrayHasKey('dummySubscription', $fields);
        $resolve = $fields['dummySubscription']->resolveFn;
        $this->assertSame('This is a placeholder subscription. Please create a subscription using the "Subscription" attribute.', $resolve());
    }

    public function testReturningAScalarDoesNotBuildTheOutputTypes(): void
    {
        $typeMapper = $this->createMock(RecursiveTypeMapperInterface::class);
        $typeMapper->expects($this->never())->method('getOutputTypes');

        $schema = new Schema(new AggregateQueryProvider([]), $typeMapper, $this->getTypeResolver(), $this->getRootTypeMapper());

        $this->assertArrayHasKey('data', GraphQL::executeQuery($schema, '{ dummyQuery }')->toArray());
    }

    public function testKeepsScalarOverridesOfTheConfig(): void
    {
        $string = new CustomScalarType(['name' => 'String', 'serialize' => static fn () => 'overridden']);
        $config = SchemaConfig::create()->setScalarOverrides([$string]);

        $schema = new Schema(new AggregateQueryProvider([]), $this->getTypeMapper(), $this->getTypeResolver(), $this->getRootTypeMapper(), $config);

        $this->assertSame(['data' => ['dummyQuery' => 'overridden']], GraphQL::executeQuery($schema, '{ dummyQuery }')->toArray());
    }

    /** A subclass that filters the lists has to be asked for them, even though its parent can find a field by name. */
    public function testFieldsRemovedByASubclassOfAggregateQueryProviderAreUnknown(): void
    {
        $fields = [];
        foreach (['visible', 'removed'] as $name) {
            $fields[$name] = new FieldDefinition(['name' => $name, 'type' => Type::string(), 'resolve' => static fn () => $name]);
        }
        $provider = $this->createStub(QueryProviderInterface::class);
        $provider->method('getQueries')->willReturn($fields);
        $provider->method('getMutations')->willReturn($fields);
        $provider->method('getSubscriptions')->willReturn($fields);

        $queryProvider = new class ([$provider]) extends AggregateQueryProvider {
            public function getQueries(): array
            {
                return array_diff_key(parent::getQueries(), ['removed' => true]);
            }

            public function getMutations(): array
            {
                return array_diff_key(parent::getMutations(), ['removed' => true]);
            }

            public function getSubscriptions(): array
            {
                return array_diff_key(parent::getSubscriptions(), ['removed' => true]);
            }
        };

        $schema = new Schema($queryProvider, $this->getTypeMapper(), $this->getTypeResolver(), $this->getRootTypeMapper());

        foreach (['Query', 'Mutation', 'Subscription'] as $typeName) {
            $operation = strtolower($typeName);
            $this->assertArrayNotHasKey('errors', GraphQL::executeQuery($schema, $operation . ' { visible }')->toArray());
            $this->assertSame(
                'Cannot query field "removed" on type "' . $typeName . '".',
                GraphQL::executeQuery($schema, $operation . ' { removed }')->toArray()['errors'][0]['message'],
            );
        }
    }
}

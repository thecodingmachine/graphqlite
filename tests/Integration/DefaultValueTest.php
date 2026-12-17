<?php

declare(strict_types=1);

namespace TheCodingMachine\GraphQLite\Tests\Integration;

use Composer\InstalledVersions;
use GraphQL\Error\DebugFlag;
use GraphQL\GraphQL;
use GraphQL\Type\Definition\InputObjectType;
use GraphQL\Type\Definition\Type;
use PHPUnit\Framework\Attributes\DataProvider;
use TheCodingMachine\GraphQLite\Schema;

use function assert;
use function version_compare;

/** How a PHP parameter's default and nullability map to a GraphQL argument or input field. */
class DefaultValueTest extends IntegrationTestCase
{
    public function testArgumentWithDefaultIsNullableOnlyWhenItsTypeIs(): void
    {
        $field = $this->getSchema()->getQueryType()->getField('articlesPage');

        $this->assertSame('Int!', $field->getArg('limit')->getType()->toString());
        $this->assertSame(25, $field->getArg('limit')->defaultValue);
        $this->assertFalse($field->getArg('limit')->isRequired());

        $this->assertSame('Int', $field->getArg('offset')->getType()->toString());
        $this->assertSame(0, $field->getArg('offset')->defaultValue);
    }

    public function testOmittedArgumentUsesDefault(): void
    {
        $schema = $this->getSchema();

        $result = GraphQL::executeQuery($schema, '{ articlesPage }');
        $this->assertSame('limit: 25, offset: 0', $this->getSuccessResult($result)['articlesPage']);

        // A nullable variable is allowed where the argument has a default, and leaving it out uses the default
        $query = 'query($limit: Int) { articlesPage(limit: $limit) }';
        $result = GraphQL::executeQuery($schema, $query, variableValues: []);
        $this->assertSame('limit: 25, offset: 0', $this->getSuccessResult($result)['articlesPage']);

        $result = GraphQL::executeQuery($schema, $query, variableValues: ['limit' => 5]);
        $this->assertSame('limit: 5, offset: 0', $this->getSuccessResult($result)['articlesPage']);
    }

    public function testNullIsRefusedUnlessTheTypeIsNullable(): void
    {
        $schema = $this->getSchema();

        $result = GraphQL::executeQuery($schema, '{ articlesPage(offset: null) }');
        $this->assertSame('limit: 25, offset: NULL', $this->getSuccessResult($result)['articlesPage']);

        // Unsafe exceptions, such as a TypeError from passing null to the resolver, are rethrown here.
        $errors = GraphQL::executeQuery($schema, '{ articlesPage(limit: null) }')
            ->toArray(DebugFlag::RETHROW_UNSAFE_EXCEPTIONS)['errors'];
        $this->assertCount(1, $errors);
        $this->assertSame('Expected value of type "Int!", found null.', $errors[0]['message']);

        $errors = GraphQL::executeQuery(
            $schema,
            'query($limit: Int) { articlesPage(limit: $limit) }',
            variableValues: ['limit' => null],
        )->toArray(DebugFlag::RETHROW_UNSAFE_EXCEPTIONS)['errors'];
        $this->assertCount(1, $errors);
        $this->assertSame('Argument "limit" of non-null type "Int!" must not be null.', $errors[0]['message']);
    }

    public function testFactoryParameterWithDefault(): void
    {
        $schema = $this->getSchema();

        $inputType = Type::getNamedType($schema->getQueryType()->getField('searchArticles')->getArg('search')->getType());
        assert($inputType instanceof InputObjectType);

        $this->assertSame('Int!', $inputType->getField('limit')->getType()->toString());
        $this->assertSame(25, $inputType->getField('limit')->defaultValue);
        $this->assertFalse($inputType->getField('limit')->isRequired());
        $this->assertSame('String', $inputType->getField('term')->getType()->toString());
        $this->assertSame('any', $inputType->getField('term')->defaultValue);
        $this->assertSame('[String!]!', $inputType->getField('tags')->getType()->toString());
        $this->assertSame([], $inputType->getField('tags')->defaultValue);

        $result = GraphQL::executeQuery($schema, '{ searchArticles(search: {}) }');
        $this->assertSame("limit: 25, term: 'any'", $this->getSuccessResult($result)['searchArticles']);

        $result = GraphQL::executeQuery($schema, '{ searchArticles(search: { limit: 5, term: null }) }');
        $this->assertSame('limit: 5, term: NULL', $this->getSuccessResult($result)['searchArticles']);

        $errors = GraphQL::executeQuery($schema, '{ searchArticles(search: { limit: null }) }')
            ->toArray(DebugFlag::RETHROW_UNSAFE_EXCEPTIONS)['errors'];
        $this->assertCount(1, $errors);
        $this->assertSame('Expected value of type "Int!", found null.', $errors[0]['message']);
    }

    public function testFactoryWithoutRequiredParametersMakesItsArgumentOptional(): void
    {
        $schema = $this->getSchema();

        $argument = $schema->getQueryType()->getField('searchArticles')->getArg('search');
        $this->assertSame('ArticleSearchInput', $argument->getType()->toString());

        $result = GraphQL::executeQuery($schema, '{ searchArticles }');
        $this->assertSame("limit: 25, term: 'any'", $this->getSuccessResult($result)['searchArticles']);
    }

    public function testSetterWithDefaultIsOptional(): void
    {
        $schema = $this->getSchema();

        $inputType = Type::getNamedType($schema->getQueryType()->getField('sortArticles')->getArg('sort')->getType());
        assert($inputType instanceof InputObjectType);

        // A setter isn't called on omission, so its default isn't the field's, and the field is optional by being nullable
        foreach (['direction' => 'String', 'fields' => '[String!]'] as $name => $type) {
            $this->assertSame($type, $inputType->getField($name)->getType()->toString());
            $this->assertFalse($inputType->getField($name)->defaultValueExists());
        }

        $result = GraphQL::executeQuery($schema, '{ sortArticles(sort: {}) }');
        $this->assertSame('ASC by title', $this->getSuccessResult($result)['sortArticles']);

        $result = GraphQL::executeQuery($schema, '{ sortArticles(sort: { direction: "DESC", fields: ["date", "title"] }) }');
        $this->assertSame('DESC by date, title', $this->getSuccessResult($result)['sortArticles']);
    }

    public function testSetterStaysRequiredWithoutDefaultOrWithNamedType(): void
    {
        $inputType = $this->getSchema()->getType('ArticleWindowInput');
        assert($inputType instanceof InputObjectType);

        foreach (['size', 'start'] as $name) {
            $this->assertSame('Int!', $inputType->getField($name)->getType()->toString(), $name);
            $this->assertTrue($inputType->getField($name)->isRequired(), $name);
        }
    }

    /**
     * GraphQL lets these nulls through, because the type is nullable to keep the field optional.
     *
     * @param array<string, mixed> $variables
     */
    #[DataProvider('nullThePhpTypeCannotHoldProvider')]
    public function testNullIsRefusedWhenThePhpTypeCannotHoldIt(string $query, array $variables, string $name): void
    {
        // Unsafe exceptions, such as a TypeError from passing the null on, are rethrown here.
        $errors = GraphQL::executeQuery($this->getSchema(), $query, variableValues: $variables)
            ->toArray(DebugFlag::RETHROW_UNSAFE_EXCEPTIONS)['errors'];
        $this->assertCount(1, $errors);
        $this->assertSame("Argument '" . $name . "' may be omitted but cannot be null", $errors[0]['message']);
    }

    /** @return iterable<string, array{string, array<string, mixed>, string}> */
    public static function nullThePhpTypeCannotHoldProvider(): iterable
    {
        yield 'setter with a default, scalar' => ['{ sortArticles(sort: { direction: null }) }', [], 'direction'];
        yield 'setter with a default, list' => ['{ sortArticles(sort: { fields: null }) }', [], 'fields'];
        yield 'argument built by a factory without required parameters' => ['{ searchArticles(search: null) }', [], 'search'];
        yield 'update input property' => [
            'mutation { updatePost(id: 1, post: { title: "Title", views: null }) { title } }',
            [],
            'views',
        ];
    }

    /**
     * A null variable for a non-null field with a default, inside an input literal. webonyx refuses it from
     * 15.53.3. Before that it passed the null on, and GraphQLite refused it.
     *
     * @param array<string, mixed> $variables
     */
    #[DataProvider('nullVariableInInputLiteralProvider')]
    public function testNullVariableInInputLiteralIsRefused(string $query, array $variables, string $argument, string $field): void
    {
        $errors = GraphQL::executeQuery($this->getSchema(), $query, variableValues: $variables)
            ->toArray(DebugFlag::RETHROW_UNSAFE_EXCEPTIONS)['errors'];
        $this->assertCount(1, $errors);

        $webonyx = InstalledVersions::getVersion('webonyx/graphql-php');
        $expected = $webonyx !== null && version_compare($webonyx, '15.53.3', '>=')
            ? 'Argument "' . $argument . '" has invalid value { ' . $field . ': $' . $field . ' }.'
            : "Argument '" . $field . "' may be omitted but cannot be null";
        $this->assertSame($expected, $errors[0]['message']);
    }

    /** @return iterable<string, array{string, array<string, mixed>, string, string}> */
    public static function nullVariableInInputLiteralProvider(): iterable
    {
        yield 'factory parameter, scalar' => [
            'query($limit: Int) { searchArticles(search: { limit: $limit }) }',
            ['limit' => null],
            'search',
            'limit',
        ];

        yield 'factory parameter, list' => [
            'query($tags: [String!]) { searchArticles(search: { tags: $tags }) }',
            ['tags' => null],
            'search',
            'tags',
        ];

        yield 'input property' => [
            'query($limit: Int) { sortArticles(sort: { limit: $limit }) }',
            ['limit' => null],
            'sort',
            'limit',
        ];
    }

    private function getSchema(): Schema
    {
        $schema = $this->mainContainer->get(Schema::class);
        assert($schema instanceof Schema);

        return $schema;
    }
}

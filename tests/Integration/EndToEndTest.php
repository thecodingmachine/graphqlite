<?php

declare(strict_types=1);

namespace TheCodingMachine\GraphQLite\Tests\Integration;

use GraphQL\Error\DebugFlag;
use GraphQL\GraphQL;
use GraphQL\Server\Helper;
use GraphQL\Server\OperationParams;
use GraphQL\Server\ServerConfig;
use GraphQL\Type\Definition\InputObjectType;
use GraphQL\Type\Definition\Type;
use GraphQL\Utils\SchemaPrinter;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Container\ContainerInterface;
use stdClass;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Cache\Psr16Cache;
use TheCodingMachine\GraphQLite\Containers\BasicAutoWiringContainer;
use TheCodingMachine\GraphQLite\Containers\EmptyContainer;
use TheCodingMachine\GraphQLite\Context\Context;
use TheCodingMachine\GraphQLite\Exceptions\WebonyxErrorHandler;
use TheCodingMachine\GraphQLite\FieldsBuilder;
use TheCodingMachine\GraphQLite\Tests\Fixtures\Inputs\ValidationException;
use TheCodingMachine\GraphQLite\Tests\Fixtures\Inputs\Validator;
use TheCodingMachine\GraphQLite\Tests\Fixtures\Integration\Models\Color;
use TheCodingMachine\GraphQLite\Tests\Fixtures\Integration\Models\Position;
use TheCodingMachine\GraphQLite\Tests\Fixtures\Integration\Models\Size;
use TheCodingMachine\GraphQLite\GraphQLRuntimeException;
use TheCodingMachine\GraphQLite\InputTypeGenerator;
use TheCodingMachine\GraphQLite\InputTypeUtils;
use TheCodingMachine\GraphQLite\Tests\Loggers\ExceptionLogger;
use TheCodingMachine\GraphQLite\Mappers\CannotMapTypeException;
use TheCodingMachine\GraphQLite\Middlewares\MissingAuthorizationException;
use TheCodingMachine\GraphQLite\Middlewares\NonBooleanSecurityResultException;
use TheCodingMachine\GraphQLite\Schema;
use TheCodingMachine\GraphQLite\SchemaFactory;
use TheCodingMachine\GraphQLite\Security\AuthenticationServiceInterface;
use TheCodingMachine\GraphQLite\Security\AuthorizationServiceInterface;
use TheCodingMachine\GraphQLite\Security\VoidAuthenticationService;
use TheCodingMachine\GraphQLite\TypeMismatchRuntimeException;
use TheCodingMachine\GraphQLite\Utils\AccessPropertyException;
use function array_filter;
use function assert;
use function count;
use function in_array;
use function json_encode;
use const JSON_PRETTY_PRINT;

class EndToEndTest extends IntegrationTestCase
{
    public function testEndToEnd(): void
    {
        $schema = $this->mainContainer->get(Schema::class);
        assert($schema instanceof Schema);

        $schema->assertValid();

        $queryString = '
        query {
            contacts {
                name
                company
                uppercaseName
                repeatName(prefix:"foo", suffix:"bar")
                repeatInnerName
                ... on User {
                    email
                }
            }
        }
        ';

        $result = GraphQL::executeQuery(
            $schema,
            $queryString,
            null,
            new Context(),
        );

        $this->assertSame([
            'contacts' => [
                [
                    'name' => 'Joe',
                    'company' => 'Joe Ltd',
                    'uppercaseName' => 'JOE',
                    'repeatName' => 'fooJoebar',
                    'repeatInnerName' => 'Joe',
                ],
                [
                    'name' => 'Bill',
                    'company' => 'Bill Ltd',
                    'uppercaseName' => 'BILL',
                    'repeatName' => 'fooBillbar',
                    'repeatInnerName' => 'Bill',
                    'email' => 'bill@example.com',
                ],

            ],
        ], $this->getSuccessResult($result));

        // Let's redo this to test cache.
        $result = GraphQL::executeQuery(
            $schema,
            $queryString,
            null,
            new Context(),
        );

        $this->assertSame([
            'contacts' => [
                [
                    'name' => 'Joe',
                    'company' => 'Joe Ltd',
                    'uppercaseName' => 'JOE',
                    'repeatName' => 'fooJoebar',
                    'repeatInnerName' => 'Joe',
                ],
                [
                    'name' => 'Bill',
                    'company' => 'Bill Ltd',
                    'uppercaseName' => 'BILL',
                    'repeatName' => 'fooBillbar',
                    'repeatInnerName' => 'Bill',
                    'email' => 'bill@example.com',
                ],

            ],
        ], $this->getSuccessResult($result));
    }

    public function testBatchPrefetching(): void
    {
        $schema = $this->mainContainer->get(Schema::class);
        assert($schema instanceof Schema);

        $schema->assertValid();

        $queryContact = 'query { contact (name: "Joe") { name  posts { id  title } } } ';
        $queryCompanyWithContact = 'query { company (id: "1"){ name contact  { name  posts { id  title } } } } ';

        $config = ServerConfig::create(
            [
                'schema' => $schema,
                'context' => new Context(),
                'queryBatching' => true,
                'errorFormatter' => [WebonyxErrorHandler::class, 'errorFormatter'],
                'errorsHandler' => [WebonyxErrorHandler::class, 'errorHandler'],
            ]
        );

        $result = (new Helper())->executeBatch(
            $config,
            [
                /** Set specific prefetch result to buffer */
                OperationParams::create(['query' => $queryContact]),
                /** Use prefetch data from previous operation instead of getting specific prefetch */
                OperationParams::create(['query' => $queryCompanyWithContact]),
            ]
        );

        $this->assertSame(
            [
                'contact' => [
                    'name' => 'Joe',
                    'posts' => [
                        [
                            'id' => 1,
                            'title' => 'First Joe post',
                        ],
                    ],
                ],
            ],
            $this->getSuccessResult($result[0])
        );

        $this->assertSame(
            [
                'company' => [
                    'name' => 'Company',
                    'contact' => [
                        'name' => 'Kate',
                        'posts' => [
                            [
                                'id' => 3,
                                'title' => 'First Kate post',
                            ],
                        ],
                    ],
                ],
            ],
            $this->getSuccessResult($result[1])
        );
    }

    public function testPrefetchingSameFieldWithDifferentArguments(): void
    {
        $schema = $this->mainContainer->get(Schema::class);
        assert($schema instanceof Schema);

        $queryString = '
        query {
            contacts {
                foo: repeatName(prefix:"foo", suffix:"")
                bar: repeatName(prefix:"bar", suffix:"")
                again: repeatName(prefix:"foo", suffix:"!")
            }
        }
        ';

        $result = GraphQL::executeQuery(
            $schema,
            $queryString,
            null,
            new Context(),
        );

        $this->assertSame([
            'contacts' => [
                [
                    'foo' => 'fooJoe',
                    'bar' => 'barJoe',
                    'again' => 'fooJoe!',
                ],
                [
                    'foo' => 'fooBill',
                    'bar' => 'barBill',
                    'again' => 'fooBill!',
                ],
            ],
        ], $this->getSuccessResult($result));
    }

    public function testDeprecatedField(): void
    {
        $schema = $this->mainContainer->get(Schema::class);
        assert($schema instanceof Schema);

        $schema->assertValid();

        $queryString = '
        query {
            contacts {
                name
                uppercaseName
                deprecatedUppercaseName
                deprecatedName
            }
        }
        ';

        $result = GraphQL::executeQuery(
            $schema,
            $queryString,
            null,
            new Context(),
        );

        $this->assertSame([
            'contacts' => [
                [
                    'name' => 'Joe',
                    'uppercaseName' => 'JOE',
                    'deprecatedUppercaseName' => 'JOE',
                    'deprecatedName' => 'Joe',
                ],
                [
                    'name' => 'Bill',
                    'uppercaseName' => 'BILL',
                    'deprecatedUppercaseName' => 'BILL',
                    'deprecatedName' => 'Bill',
                ],

            ],
        ], $this->getSuccessResult($result));

        // Let's introspect to see if the field is marked as deprecated
        // in the resulting GraphQL schema
        $queryString = '
            query deprecatedField {
              __type(name: "Contact") {
                fields(includeDeprecated: true) {
                  name
                  isDeprecated
                  deprecationReason
                }
              }
            }
        ';

        $result = GraphQL::executeQuery(
            $schema,
            $queryString,
            null,
            new Context(),
        );

        $fields = $this->getSuccessResult($result)['__type']['fields'];
        $deprecatedFields = [
            'deprecatedUppercaseName',
            'deprecatedName',
        ];
        $fields = array_filter($fields, static function ($field) use ($deprecatedFields) {
            if (in_array($field['name'], $deprecatedFields)) {
                return true;
            }
            return false;
        });
        $this->assertCount(
            count($deprecatedFields),
            $fields,
            'Missing deprecated fields on GraphQL Schema',
        );
        foreach ($fields as $field) {
            $this->assertTrue(
                $field['isDeprecated'],
                'Field ' . $field['name'] . ' must be marked deprecated, but is not',
            );
            $this->assertStringContainsString(
                'use field ',
                $field['deprecationReason'],
                'Field ' . $field['name'] . ' is misssing a deprecation reason',
            );
        }
    }

    public function testPrefetchException(): void
    {
        $schema = $this->mainContainer->get(Schema::class);
        assert($schema instanceof Schema);

        $schema->assertValid();

        $queryString = '
        query {
            contacts {
                name
                company
                uppercaseName
                repeatName(prefix:"foo", suffix:"bar")
                repeatInnerName
                ... on User {
                    email
                }
            }
        }
        ';

        $result = GraphQL::executeQuery(
            $schema,
            $queryString,
        );

        $this->expectException(GraphQLRuntimeException::class);
        $this->expectExceptionMessage('When using "prefetch", you should ensure that the GraphQL execution "context" (passed to the GraphQL::executeQuery method) is an instance of \\TheCodingMachine\\GraphQLite\\Context');
        $result->toArray(DebugFlag::RETHROW_INTERNAL_EXCEPTIONS);
    }

    public function testEndToEndInputTypeDate(): void
    {
        $schema = $this->mainContainer->get(Schema::class);
        assert($schema instanceof Schema);
        $queryString = '
        mutation {
          saveBirthDate(birthDate: "1942-12-24T00:00:00+00:00")  {
            name
            birthDate
          }
        }
        ';

        $result = GraphQL::executeQuery(
            $schema,
            $queryString,
        );

        $this->assertSame([
            'saveBirthDate' => [
                'name' => 'Bill',
                'birthDate' => '1942-12-24T00:00:00+00:00',
            ],
        ], $this->getSuccessResult($result));
    }

    public function testEndToEndInputTypeDateAsParam(): void
    {
        $schema = $this->mainContainer->get(Schema::class);
        assert($schema instanceof Schema);
        $queryString = '
        mutation($birthDate: DateTime!) {
          saveBirthDate(birthDate: $birthDate) {
            name
            birthDate
          }
        }
        ';

        $result = GraphQL::executeQuery(
            $schema,
            $queryString,
            null,
            null,
            ['birthDate' => '1942-12-24T00:00:00+00:00'],
        );

        $this->assertSame([
            'saveBirthDate' => [
                'name' => 'Bill',
                'birthDate' => '1942-12-24T00:00:00+00:00',
            ],
        ], $this->getSuccessResult($result));
    }

    public function testEndToEndInputType(): void
    {
        $schema = $this->mainContainer->get(Schema::class);
        assert($schema instanceof Schema);
        $queryString = '
        mutation {
          saveContact(
            contact: {
                name: "foo",
                birthDate: "1942-12-24T00:00:00+00:00",
                relations: [
                    {
                        name: "bar"
                    }
                ]
            }
          ) {
            name,
            birthDate,
            relations {
              name
            }
          }
        }
        ';

        $result = GraphQL::executeQuery(
            $schema,
            $queryString,
        );

        $this->assertSame([
            'saveContact' => [
                'name' => 'foo',
                'birthDate' => '1942-12-24T00:00:00+00:00',
                'relations' => [
                    ['name' => 'bar'],
                ],
            ],
        ], $this->getSuccessResult($result));
    }

    public function testEndToEndPorpaginas(): void
    {
        $schema = $this->mainContainer->get(Schema::class);
        assert($schema instanceof Schema);

        $queryString = '
        query {
            contactsIterator {
                items(limit: 1, offset: 1) {
                    name
                    uppercaseName
                    ... on User {
                        email
                    }
                }
                count
            }
        }
        ';

        $result = GraphQL::executeQuery(
            $schema,
            $queryString,
        );

        $this->assertSame([
            'contactsIterator' => [
                'items' => [
                    [
                        'name' => 'Bill',
                        'uppercaseName' => 'BILL',
                        'email' => 'bill@example.com',
                    ],
                ],
                'count' => 2,
            ],
        ], $this->getSuccessResult($result));

        // Let's redo this to test cache.
        $result = GraphQL::executeQuery(
            $schema,
            $queryString,
        );

        $this->assertSame([
            'contactsIterator' => [
                'items' => [
                    [
                        'name' => 'Bill',
                        'uppercaseName' => 'BILL',
                        'email' => 'bill@example.com',
                    ],
                ],
                'count' => 2,
            ],
        ], $this->getSuccessResult($result));

        // Let's run a query with no limit but an offset
        $invalidQueryString = '
        query {
            contactsIterator {
                items(offset: 1) {
                    name
                    ... on User {
                        email
                    }
                }
                count
            }
        }
        ';

        $result = GraphQL::executeQuery(
            $schema,
            $invalidQueryString,
        );

        $this->assertSame('In the items field of a result set, you cannot add a "offset" without also adding a "limit"', $result->toArray(DebugFlag::RETHROW_UNSAFE_EXCEPTIONS)['errors'][0]['message']);

        // Let's run a query with no limit offset
        $invalidQueryString = '
        query {
            contactsIterator {
                items {
                    name
                    ... on User {
                        email
                    }
                }
                count
            }
        }
        ';

        $result = GraphQL::executeQuery(
            $schema,
            $invalidQueryString,
        );

        $this->assertSame([
            'contactsIterator' => [
                'items' => [
                    ['name' => 'Joe'],
                    [
                        'name' => 'Bill',
                        'email' => 'bill@example.com',
                    ],
                ],
                'count' => 2,
            ],
        ], $this->getSuccessResult($result));
    }

    public function testEndToEndPorpaginasOnScalarType(): void
    {
        $schema = $this->mainContainer->get(Schema::class);
        assert($schema instanceof Schema);

        $queryString = '
        query {
            contactsNamesIterator {
                items(limit: 1, offset: 1)
                count
            }
        }
        ';

        $result = GraphQL::executeQuery(
            $schema,
            $queryString,
        );

        $this->assertSame([
            'contactsNamesIterator' => [
                'items' => ['Bill'],
                'count' => 2,
            ],
        ], $this->getSuccessResult($result));
    }

    /**
     * This tests is used to be sure that the PorpaginasIterator types are not mixed up when cached (because it has a subtype)
     */
    public function testEndToEnd2Iterators(): void
    {
        $schema = $this->mainContainer->get(Schema::class);
        assert($schema instanceof Schema);

        $queryString = '
        query {
            contactsIterator {
                items(limit: 1, offset: 1) {
                    name
                    uppercaseName
                    ... on User {
                        email
                    }
                }
                count
            }
            products {
                items {
                    name
                    price
                    unauthorized
                }
                count
            }
        }
        ';

        $result = GraphQL::executeQuery(
            $schema,
            $queryString,
        );

        $this->assertSame([
            'contactsIterator' => [
                'items' => [
                    [
                        'name' => 'Bill',
                        'uppercaseName' => 'BILL',
                        'email' => 'bill@example.com',
                    ],
                ],
                'count' => 2,
            ],
            'products' => [
                'items' => [
                    [
                        'name' => 'Foo',
                        'price' => 42.0,
                        'unauthorized' => null,
                    ],
                ],
                'count' => 1,
            ],
        ], $this->getSuccessResult($result));
    }

    public function testEndToEndStaticFactories(): void
    {
        $schema = $this->mainContainer->get(Schema::class);
        assert($schema instanceof Schema);

        $queryString = '
        query {
            echoFilters(filter: {values: ["foo", "bar"], moreValues: [12, 42], evenMoreValues: [62]})
        }
        ';

        $result = GraphQL::executeQuery(
            $schema,
            $queryString,
        );

        $this->assertSame([
            'echoFilters' => ['foo', 'bar', '12', '42', '62'],
        ], $this->getSuccessResult($result));

        // Call again to test ClassFinderTypeMapper cache
        $result = GraphQL::executeQuery(
            $schema,
            $queryString,
        );

        $this->assertSame([
            'echoFilters' => ['foo', 'bar', '12', '42', '62'],
        ], $this->getSuccessResult($result));
    }

    public function testNonNullableTypesWithOptionnalFactoryArguments(): void
    {
        $schema = $this->mainContainer->get(Schema::class);
        assert($schema instanceof Schema);

        $queryString = '
        query {
            echoFilters
        }
        ';

        $result = GraphQL::executeQuery(
            $schema,
            $queryString,
        );

        $this->assertSame([
            'echoFilters' => [],
        ], $this->getSuccessResult($result));
    }

    public function testNullableTypesWithOptionnalFactoryArguments(): void
    {
        $schema = $this->mainContainer->get(Schema::class);
        assert($schema instanceof Schema);

        $queryString = '
        query {
            echoNullableFilters
        }
        ';

        $result = GraphQL::executeQuery(
            $schema,
            $queryString,
        );

        $this->assertSame(['echoNullableFilters' => null], $this->getSuccessResult($result));
    }

    public function testEndToEndResolveInfo(): void
    {
        $schema = $this->mainContainer->get(Schema::class);
        assert($schema instanceof Schema);

        $queryString = '
        query {
            echoResolveInfo
        }
        ';

        $result = GraphQL::executeQuery(
            $schema,
            $queryString,
        );

        $this->assertSame(['echoResolveInfo' => 'echoResolveInfo'], $this->getSuccessResult($result));
    }

    public function testEndToEndRightIssues(): void
    {
        $schema = $this->mainContainer->get(Schema::class);
        assert($schema instanceof Schema);

        $queryString = '
        query {
            contacts {
                name
                onlyLogged
                secret
            }
        }
        ';

        $result = GraphQL::executeQuery(
            $schema,
            $queryString,
        );

        $this->assertSame('You need to be logged to access this field', $result->toArray(DebugFlag::RETHROW_UNSAFE_EXCEPTIONS)['errors'][0]['message']);

        $queryString = '
        query {
            contacts {
                name
                forLogged
            }
        }
        ';

        $result = GraphQL::executeQuery(
            $schema,
            $queryString,
        );

        $this->assertSame('You need to be logged to access this field', $result->toArray(DebugFlag::RETHROW_UNSAFE_EXCEPTIONS)['errors'][0]['message']);

        $queryString = '
        query {
            contacts {
                secret
            }
        }
        ';

        $result = GraphQL::executeQuery(
            $schema,
            $queryString,
        );

        $this->assertSame('You do not have sufficient rights to access this field', $result->toArray(DebugFlag::RETHROW_UNSAFE_EXCEPTIONS)['errors'][0]['message']);

        $queryString = '
        query {
            contacts {
                withRight
            }
        }
        ';

        $result = GraphQL::executeQuery(
            $schema,
            $queryString,
        );

        $this->assertSame('You do not have sufficient rights to access this field', $result->toArray(DebugFlag::RETHROW_UNSAFE_EXCEPTIONS)['errors'][0]['message']);

        $queryString = '
        query {
            contacts {
                name
                hidden
            }
        }
        ';

        $result = GraphQL::executeQuery(
            $schema,
            $queryString,
        );

        $this->assertSame('Cannot query field "hidden" on type "ContactInterface".', $result->toArray(DebugFlag::RETHROW_UNSAFE_EXCEPTIONS)['errors'][0]['message']);
    }

    public function testAutowireService(): void
    {
        $schema = $this->mainContainer->get(Schema::class);
        assert($schema instanceof Schema);

        $queryString = '
        query {
            contacts {
                injectService
            }
        }
        ';

        $result = GraphQL::executeQuery(
            $schema,
            $queryString,
        );

        $this->assertSame([
            'contacts' => [
                ['injectService' => 'OK'],
                ['injectService' => 'OK'],

            ],
        ], $this->getSuccessResult($result));
    }

    public function testParameterAnnotationsInSourceField(): void
    {
        $schema = $this->mainContainer->get(Schema::class);
        assert($schema instanceof Schema);

        $queryString = '
        query {
            contacts {
                injectServiceFromExternal
            }
        }
        ';

        $result = GraphQL::executeQuery(
            $schema,
            $queryString,
        );

        $this->assertSame([
            'contacts' => [
                ['injectServiceFromExternal' => 'OK'],
                ['injectServiceFromExternal' => 'OK'],

            ],
        ], $this->getSuccessResult($result));
    }

    public function testEndToEndEnums(): void
    {
        $schema = $this->mainContainer->get(Schema::class);
        assert($schema instanceof Schema);

        $queryString = '
        query {
            echoProductType(productType: NON_FOOD)
        }
        ';

        $result = GraphQL::executeQuery(
            $schema,
            $queryString,
        );

        $this->assertSame(['echoProductType' => 'NON_FOOD'], $this->getSuccessResult($result));
    }

    public function testEndToEndEnums2(): void
    {
        $schema = $this->mainContainer->get(Schema::class);
        assert($schema instanceof Schema);

        $queryString = '
        query {
            echoSomeProductType
        }
        ';

        $result = GraphQL::executeQuery(
            $schema,
            $queryString,
        );

        $this->assertSame(['echoSomeProductType' => 'FOOD'], $this->getSuccessResult($result));
    }

    public function testEndToEndEnums3(): void
    {
        $schema = $this->mainContainer->get(Schema::class);
        assert($schema instanceof Schema);

        $queryString = '
        query echo($productType: ProductTypes!) {
            echoProductType(productType: $productType)
        }
        ';

        $variables = ['productType' => 'NON_FOOD'];

        $result = GraphQL::executeQuery(
            $schema,
            $queryString,
            null,
            null,
            $variables,
        );

        $this->assertSame(['echoProductType' => 'NON_FOOD'], $this->getSuccessResult($result));
    }

    public function testEndToEndMutationNativeEnums(): void
    {
        $schema = $this->mainContainer->get(Schema::class);
        assert($schema instanceof Schema);

        $gql = '
        mutation($size:Size!) {
            singleEnum(size: $size)
        }
        ';
        $result = GraphQL::executeQuery(
            $schema,
            $gql,
            variableValues: [
                'size' => Size::L->name,
            ],
        );

        $this->assertSame([
            'singleEnum' => 'L',
        ], $this->getSuccessResult($result));
    }

    public function testEndToEndInputVars(): void
    {
        $schema = $this->mainContainer->get(Schema::class);
        assert($schema instanceof Schema);

        $queryString = '
            mutation ($contact: ContactInput!) {
                saveContact(contact: $contact) {
                    name,
                    birthDate
                }
            }
        ';

        $result = GraphQL::executeQuery(
            $schema,
            $queryString,
            variableValues: [
                'contact' => [
                    'name' => "foo",
                    'birthDate' => "1942-12-24T00:00:00+00:00"
                ]
            ]
        );

        $this->assertSame([
            'saveContact' => [
                'name' => 'foo',
                'birthDate' => '1942-12-24T00:00:00+00:00'
            ],
        ], $this->getSuccessResult($result));
    }

    public function testEndToEndNativeEnums(): void
    {
        $schema = $this->mainContainer->get(Schema::class);
        assert($schema instanceof Schema);

        $gql = '
            query {
                button(color: red, size: M, state: Off) {
                    color
                    size
                    state
                }
            }
        ';

        $result = GraphQL::executeQuery(
            $schema,
            $gql,
        );

        $this->assertSame([
            'button' => [
                'color' => 'red',
                'size' => 'M',
                'state' => 'Off',
            ],
        ], $this->getSuccessResult($result));

        $gql = '
            mutation($color:Color!,$size:Size!,$state:Position!) {
                updateButton(color: $color, size: $size, state: $state) {
                    color
                    size
                    state
                }
            }
        ';

        $result = GraphQL::executeQuery(
            $schema,
            $gql,
            variableValues: [
                'color' => Color::Red->value,
                'size' => Size::M->name,
                'state' => Position::Off->name,
            ],
        );
        $this->assertSame([
            'updateButton' => [
                'color' => 'red',
                'size' => 'M',
                'state' => 'Off',
            ],
        ], $this->getSuccessResult($result));

        $gql = '
            mutation($size:Size!) {
                singleEnum(size: $size)
            }
        ';

        $result = GraphQL::executeQuery(
            $schema,
            $gql,
            variableValues: [
                'size' => Size::L->name,
            ],
        );
        $this->assertSame([
            'singleEnum' => 'L',
        ], $this->getSuccessResult($result));
    }

    public function testEndToEndDateTime(): void
    {
        $schema = $this->mainContainer->get(Schema::class);
        assert($schema instanceof Schema);

        $queryString = '
        query {
            echoDate(date: "2019-05-05T01:02:03+00:00")
        }
        ';

        $result = GraphQL::executeQuery(
            $schema,
            $queryString,
        );

        $this->assertSame(['echoDate' => '2019-05-05T01:02:03+00:00'], $this->getSuccessResult($result));
    }

    public function testEndToEndErrorHandlingOfInconstentTypesInArrays(): void
    {
        $schema = $this->mainContainer->get(Schema::class);
        assert($schema instanceof Schema);

        $queryString = '
        query {
            productsBadType {
                name
            }
        }
        ';

        $result = GraphQL::executeQuery(
            $schema,
            $queryString,
        );

        $this->expectException(TypeMismatchRuntimeException::class);
        $this->expectExceptionMessage('In TheCodingMachine\\GraphQLite\\Tests\\Fixtures\\Integration\\Controllers\\ProductController::getProductsBadType() (declaring field "productsBadType"): Expected resolved value to be an object but got "array"');
        $result->toArray(DebugFlag::RETHROW_INTERNAL_EXCEPTIONS);
    }

    public function testEndToEndNonDefaultOutputType(): void
    {
        $schema = $this->mainContainer->get(Schema::class);
        assert($schema instanceof Schema);

        $queryString = '
        query {
            otherContact {
                name
                fullName
                phone
            }
        }
        ';

        $result = GraphQL::executeQuery(
            $schema,
            $queryString,
        );

        $this->assertSame([
            'otherContact' => [
                'name' => 'Joe',
                'fullName' => 'JOE',
                'phone' => '0123456789',
            ],
        ], $this->getSuccessResult($result));
    }

    public function testEndToEndSecurityAnnotation(): void
    {
        $schema = $this->mainContainer->get(Schema::class);
        assert($schema instanceof Schema);

        $queryString = '
        query {
            secretPhrase(secret: "foo")
        }
        ';

        $result = GraphQL::executeQuery(
            $schema,
            $queryString,
        );

        $this->assertSame(['secretPhrase' => 'you can see this secret only if passed parameter is "foo"'], $this->getSuccessResult($result));

        $queryString = '
        query {
            secretPhrase(secret: "bar")
        }
        ';

        $result = GraphQL::executeQuery(
            $schema,
            $queryString,
        );

        $this->expectException(MissingAuthorizationException::class);
        $this->expectExceptionMessage('Wrong secret passed');
        $result->toArray(DebugFlag::RETHROW_INTERNAL_EXCEPTIONS);
    }

    public function testEndToEndSecurityRule(): void
    {
        $schema = $this->mainContainer->get(Schema::class);
        assert($schema instanceof Schema);

        $result = GraphQL::executeQuery($schema, '
        query {
            secretPhraseByRule(secret: "foo")
        }
        ');

        $this->assertSame(['secretPhraseByRule' => 'you can see this secret only if passed parameter is "foo"'], $this->getSuccessResult($result));

        $result = GraphQL::executeQuery($schema, '
        query {
            secretPhraseByRule(secret: "bar")
        }
        ');

        $this->expectException(MissingAuthorizationException::class);
        $this->expectExceptionMessage('Wrong secret passed');
        $result->toArray(DebugFlag::RETHROW_INTERNAL_EXCEPTIONS);
    }

    /**
     * A rule type-hinting SecurityRuleContextInterface rather than the concrete context is invoked
     * exactly like any other, through a real schema and a real query.
     *
     * The rule reads its arguments with getArguments(), the accessor that exists because an
     * interface cannot declare the readonly properties on PHP 8.2.
     */
    public function testEndToEndSecurityRuleTypeHintingTheContract(): void
    {
        $schema = $this->mainContainer->get(Schema::class);
        assert($schema instanceof Schema);

        $result = GraphQL::executeQuery($schema, '
        query {
            secretPhraseByContractRule(secret: "foo")
        }
        ');

        $this->assertSame(
            ['secretPhraseByContractRule' => 'you can see this secret only if passed parameter is "foo"'],
            $this->getSuccessResult($result),
        );

        $result = GraphQL::executeQuery($schema, '
        query {
            secretPhraseByContractRule(secret: "bar")
        }
        ');

        $this->expectException(MissingAuthorizationException::class);
        $this->expectExceptionMessage('Wrong secret passed');
        $result->toArray(DebugFlag::RETHROW_INTERNAL_EXCEPTIONS);
    }

    /**
     * An invokable object is how a rule is parameterized: attribute arguments are constant
     * expressions, so a callable written in an attribute cannot capture or partially apply.
     */
    public function testEndToEndSecurityRuleAsInvokableObject(): void
    {
        $schema = $this->mainContainer->get(Schema::class);
        assert($schema instanceof Schema);

        $result = GraphQL::executeQuery($schema, '
        query {
            nullableSecretPhraseByRule(secret: "foo")
        }
        ');

        $this->assertSame(['nullableSecretPhraseByRule' => 'you can see this secret only if passed parameter is "foo"'], $this->getSuccessResult($result));

        $result = GraphQL::executeQuery($schema, '
        query {
            nullableSecretPhraseByRule(secret: "bar")
        }
        ');

        $this->assertSame(['nullableSecretPhraseByRule' => null], $this->getSuccessResult($result));
    }

    /**
     * A rule parameterized by its constructor makes the authorization decision.
     *
     * #[Security(rule: new PageSizeWithin(100))] guards this field. The two queries below differ
     * only in the requested page size, and the 100 passed to the constructor is the only thing
     * that separates them: 50 is served, 500 is refused.
     */
    public function testEndToEndSecurityRuleParameterizedByItsConstructor(): void
    {
        $schema = $this->mainContainer->get(Schema::class);
        assert($schema instanceof Schema);

        $result = GraphQL::executeQuery($schema, '
        query {
            pagedSecret(first: 50)
        }
        ');

        $this->assertSame(
            ['pagedSecret' => 'you can see this secret only if first is within the configured limit'],
            $this->getSuccessResult($result),
        );

        $result = GraphQL::executeQuery($schema, '
        query {
            pagedSecret(first: 500)
        }
        ');

        $this->expectException(MissingAuthorizationException::class);
        $this->expectExceptionMessage('Page size too large');
        $result->toArray(DebugFlag::RETHROW_INTERNAL_EXCEPTIONS);
    }

    /**
     * The boundary itself: 100 is allowed, 101 is not.
     */
    public function testEndToEndSecurityRuleEnforcesItsConstructorBoundaryExactly(): void
    {
        $schema = $this->mainContainer->get(Schema::class);
        assert($schema instanceof Schema);

        $result = GraphQL::executeQuery($schema, '
        query {
            pagedSecret(first: 100)
        }
        ');

        $this->assertSame(
            ['pagedSecret' => 'you can see this secret only if first is within the configured limit'],
            $this->getSuccessResult($result),
        );

        $result = GraphQL::executeQuery($schema, '
        query {
            pagedSecret(first: 101)
        }
        ');

        $this->expectException(MissingAuthorizationException::class);
        $result->toArray(DebugFlag::RETHROW_INTERNAL_EXCEPTIONS);
    }

    /**
     * A rule stating its own refusal message is denied with it, with no `message:` on the field.
     *
     * The same rule guards `pagedSecret`, which does write a `message:` and is refused with that
     * one instead: the field author's message outranks the rule's.
     */
    public function testEndToEndSecurityRuleSuppliesItsOwnRefusalMessage(): void
    {
        $schema = $this->mainContainer->get(Schema::class);
        assert($schema instanceof Schema);

        $result = GraphQL::executeQuery($schema, '
        query {
            pagedSecretUsingTheRuleMessage(first: 5)
        }
        ');

        $this->assertSame(
            ['pagedSecretUsingTheRuleMessage' => 'you can see this secret only if first is within the configured limit'],
            $this->getSuccessResult($result),
        );

        $result = GraphQL::executeQuery($schema, '
        query {
            pagedSecretUsingTheRuleMessage(first: 11)
        }
        ');

        $this->expectException(MissingAuthorizationException::class);
        $this->expectExceptionMessage('Page size must be at most 10.');
        $result->toArray(DebugFlag::RETHROW_INTERNAL_EXCEPTIONS);
    }

    /**
     * The rule equivalent of the `this` expression variable.
     */
    public function testEndToEndSecurityRuleReadingTheSource(): void
    {
        $schema = $this->mainContainer->get(Schema::class);
        assert($schema instanceof Schema);

        $result = GraphQL::executeQuery($schema, '
        query {
            secretUsingSourceByRule(secret:"41")
        }
        ');

        $this->assertSame('Access denied.', $result->toArray(DebugFlag::RETHROW_UNSAFE_EXCEPTIONS)['errors'][0]['message']);

        $result = GraphQL::executeQuery($schema, '
        query {
            secretUsingSourceByRule(secret:"42")
        }
        ');

        $this->assertSame('you can see this secret only if isAllowed() returns true', $result->toArray(DebugFlag::RETHROW_UNSAFE_EXCEPTIONS)['data']['secretUsingSourceByRule']);
    }

    public function testEndToEndSecurityRuleDeniesWithoutUser(): void
    {
        $schema = $this->mainContainer->get(Schema::class);
        assert($schema instanceof Schema);

        $result = GraphQL::executeQuery($schema, '
        query {
            secretUsingUserByRule
        }
        ');

        $this->assertSame('Access denied.', $result->toArray(DebugFlag::RETHROW_UNSAFE_EXCEPTIONS)['errors'][0]['message']);
    }

    /**
     * A rule must return a bool. Expressions are evaluated loosely; rules deliberately are not.
     */
    public function testEndToEndSecurityRuleRejectsNonBooleanReturn(): void
    {
        $schema = $this->mainContainer->get(Schema::class);
        assert($schema instanceof Schema);

        $result = GraphQL::executeQuery($schema, '
        query {
            secretWithNonBooleanRule
        }
        ');

        $this->expectException(NonBooleanSecurityResultException::class);
        $this->expectExceptionMessage('must return a bool, but returned string');
        $result->toArray(DebugFlag::RETHROW_INTERNAL_EXCEPTIONS);
    }

    /**
     * Expressions are held to the same contract as rules: a truthy non-bool is rejected rather
     * than silently granting access.
     */
    public function testEndToEndSecurityExpressionRejectsNonBooleanResult(): void
    {
        $schema = $this->mainContainer->get(Schema::class);
        assert($schema instanceof Schema);

        $result = GraphQL::executeQuery($schema, '
        query {
            secretWithNonBooleanExpression
        }
        ');

        $this->expectException(NonBooleanSecurityResultException::class);
        $this->expectExceptionMessage('must evaluate to a bool, but evaluated to string');
        $result->toArray(DebugFlag::RETHROW_INTERNAL_EXCEPTIONS);
    }

    public function testEndToEndSecurityFailWithAnnotation(): void
    {
        $schema = $this->mainContainer->get(Schema::class);
        assert($schema instanceof Schema);

        // Test with failWith attribute
        $queryString = '
        query {
            nullableSecretPhrase(secret: "bar")
        }
        ';

        $result = GraphQL::executeQuery(
            $schema,
            $queryString,
        );

        $this->assertSame(['nullableSecretPhrase' => null], $this->getSuccessResult($result));

        // Test with @FailWith annotation
        $queryString = '
        query {
            nullableSecretPhrase2(secret: "bar")
        }
        ';

        $result = GraphQL::executeQuery(
            $schema,
            $queryString,
        );

        $this->assertSame(['nullableSecretPhrase2' => null], $this->getSuccessResult($result));

        // Test with @FailWith annotation on property
        $queryString = '
        query {
            contacts {
              failWithNull
            }
        }
        ';

        $result = GraphQL::executeQuery(
            $schema,
            $queryString,
        );

        $data = $this->getSuccessResult($result);
        $this->assertSame(null, $data['contacts'][0]['failWithNull']);
    }

    public function testEndToEndSecurityWithUser(): void
    {
        $schema = $this->mainContainer->get(Schema::class);
        assert($schema instanceof Schema);

        // Test with failWith attribute
        $queryString = '
        query {
            secretUsingUser
        }
        ';

        $result = GraphQL::executeQuery(
            $schema,
            $queryString,
        );

        $this->assertSame('Access denied.', $result->toArray(DebugFlag::RETHROW_UNSAFE_EXCEPTIONS)['errors'][0]['message']);
    }

    public function testEndToEndSecurityWithUserConnected(): void
    {
        $container = $this->createContainer([
            AuthenticationServiceInterface::class => static function () {
                return new class implements AuthenticationServiceInterface {
                    public function isLogged(): bool
                    {
                        return true;
                    }

                    public function getUser(): object|null
                    {
                        $user = new stdClass();
                        $user->bar = 42;
                        return $user;
                    }
                };
            },
            AuthorizationServiceInterface::class => static function () {
                return new class implements AuthorizationServiceInterface {
                    public function isAllowed(string $right, $subject = null): bool
                    {
                        return $right === 'CAN_EDIT' && $subject->bar === 42;
                    }
                };
            },

        ]);

        $schema = $container->get(Schema::class);
        assert($schema instanceof Schema);

        // Test with failWith attribute
        $queryString = '
        query {
            secretUsingUser
        }
        ';

        $result = GraphQL::executeQuery(
            $schema,
            $queryString,
        );

        $this->assertSame('you can see this secret only if user.bar is set to 42', $result->toArray(DebugFlag::RETHROW_UNSAFE_EXCEPTIONS)['data']['secretUsingUser']);

        // Test with failWith attribute
        $queryString = '
        query {
            secretUsingIsGranted
        }
        ';

        $result = GraphQL::executeQuery(
            $schema,
            $queryString,
        );

        $this->assertSame('you can see this secret only if user has right "CAN_EDIT"', $result->toArray(DebugFlag::RETHROW_UNSAFE_EXCEPTIONS)['data']['secretUsingIsGranted']);
    }

    /**
     * The rule equivalents of `user`, `is_granted()` and `is_logged()`, proving a rule reaches the
     * same authentication and authorization services the expression functions do.
     */
    public function testEndToEndSecurityRuleWithUserConnected(): void
    {
        $container = $this->createContainer([
            AuthenticationServiceInterface::class => static function () {
                return new class implements AuthenticationServiceInterface {
                    public function isLogged(): bool
                    {
                        return true;
                    }

                    public function getUser(): object|null
                    {
                        $user = new stdClass();
                        $user->bar = 42;
                        return $user;
                    }
                };
            },
            AuthorizationServiceInterface::class => static function () {
                return new class implements AuthorizationServiceInterface {
                    public function isAllowed(string $right, $subject = null): bool
                    {
                        return $right === 'CAN_EDIT' && $subject->bar === 42;
                    }
                };
            },
        ]);

        $schema = $container->get(Schema::class);
        assert($schema instanceof Schema);

        $result = GraphQL::executeQuery($schema, '
        query {
            secretUsingUserByRule
        }
        ');

        $this->assertSame('you can see this secret only if user.bar is set to 42', $result->toArray(DebugFlag::RETHROW_UNSAFE_EXCEPTIONS)['data']['secretUsingUserByRule']);

        $result = GraphQL::executeQuery($schema, '
        query {
            secretUsingIsGrantedByRule
        }
        ');

        $this->assertSame('you can see this secret only if user has right "CAN_EDIT"', $result->toArray(DebugFlag::RETHROW_UNSAFE_EXCEPTIONS)['data']['secretUsingIsGrantedByRule']);

        // #[Security] is repeatable and every annotation must pass, whichever form each one uses.
        $result = GraphQL::executeQuery($schema, '
        query {
            secretUsingExpressionAndRule(secret: "foo")
        }
        ');

        $this->assertSame('you can see this secret only if both checks pass', $result->toArray(DebugFlag::RETHROW_UNSAFE_EXCEPTIONS)['data']['secretUsingExpressionAndRule']);

        // The expression half denies.
        $result = GraphQL::executeQuery($schema, '
        query {
            secretUsingExpressionAndRule(secret: "bar")
        }
        ');

        $this->assertSame('Access denied.', $result->toArray(DebugFlag::RETHROW_UNSAFE_EXCEPTIONS)['errors'][0]['message']);
    }

    public function testEndToEndSecurityWithThis(): void
    {
        $schema = $this->mainContainer->get(Schema::class);
        assert($schema instanceof Schema);

        $queryString = '
        query {
            secretUsingThis(secret:"41")
        }
        ';

        $result = GraphQL::executeQuery(
            $schema,
            $queryString,
        );

        $this->assertSame('Access denied.', $result->toArray(DebugFlag::RETHROW_UNSAFE_EXCEPTIONS)['errors'][0]['message']);

        $queryString = '
        query {
            secretUsingThis(secret:"42")
        }
        ';

        $result = GraphQL::executeQuery(
            $schema,
            $queryString,
        );

        $this->assertSame('you can see this secret only if isAllowed() returns true', $result->toArray(DebugFlag::RETHROW_UNSAFE_EXCEPTIONS)['data']['secretUsingThis']);
    }

    public function testEndToEndSecurityInField(): void
    {
        $schema = $this->mainContainer->get(Schema::class);
        assert($schema instanceof Schema);

        $queryString = '
        query {
            products {
                items {
                    margin(secret: "12")
                }
            }
        }
        ';

        $result = GraphQL::executeQuery(
            $schema,
            $queryString,
        );

        $this->assertSame('Access denied.', $result->toArray(DebugFlag::RETHROW_UNSAFE_EXCEPTIONS)['errors'][0]['message']);

        $queryString = '
        query {
            contacts {
                secured
            }
        }
        ';

        $result = GraphQL::executeQuery(
            $schema,
            $queryString,
        );

        $this->assertSame('Access denied.', $result->toArray(DebugFlag::RETHROW_UNSAFE_EXCEPTIONS)['errors'][0]['message']);
    }

    /**
     * Regression test for #[Security] on an #[ExtendType] field method.
     *
     * SecurityFieldMiddleware captures $parameters at process() time, but
     * QueryField::fromFieldDescriptor prepends an implicit SourceParameter
     * AFTER the middleware runs when isInjectSource() is true. At runtime the
     * resolver receives N+1 args for N captured parameter names, which used
     * to blow array_combine() up with "Argument #1 ($keys) and argument #2
     * ($values) must have the same number of elements".
     */
    public function testEndToEndSecurityOnExtendTypeField(): void
    {
        // No logged-in user → the Security expression `user.bar == 42` fails, failWith returns null.
        $schema = $this->mainContainer->get(Schema::class);
        assert($schema instanceof Schema);

        $queryString = '
        query {
            contacts {
                name
                extendedSecretName
                sourceAwareSecretName
            }
        }
        ';

        $result = GraphQL::executeQuery($schema, $queryString);
        $data = $this->getSuccessResult($result);
        $this->assertSame('Joe', $data['contacts'][0]['name']);
        $this->assertNull($data['contacts'][0]['extendedSecretName']);
        $this->assertNull($data['contacts'][0]['sourceAwareSecretName']);

        // Logged-in user with bar=42 → the Security expression passes and the field returns the name.
        $container = $this->createContainer([
            AuthenticationServiceInterface::class => static function () {
                return new class implements AuthenticationServiceInterface {
                    public function isLogged(): bool
                    {
                        return true;
                    }

                    public function getUser(): object|null
                    {
                        $user = new stdClass();
                        $user->bar = 42;
                        return $user;
                    }
                };
            },
        ]);

        $schema = $container->get(Schema::class);
        assert($schema instanceof Schema);

        $result = GraphQL::executeQuery($schema, $queryString);
        $data = $this->getSuccessResult($result);
        $this->assertSame('Joe', $data['contacts'][0]['extendedSecretName']);
        $this->assertSame('Joe', $data['contacts'][0]['sourceAwareSecretName']);
    }

    public function testEndToEndUnions(): void
    {
        $schema = $this->mainContainer->get(Schema::class);
        assert($schema instanceof Schema);

        $queryString = '
        query {
            getProduct{
                __typename
                ... on SpecialProduct{
                    name
                    special
                }
            }
        }
        ';

        $result = GraphQL::executeQuery(
            $schema,
            $queryString,
        );
        $resultArray = $result->toArray(DebugFlag::RETHROW_UNSAFE_EXCEPTIONS);

        $this->assertEquals('SpecialProduct', $resultArray['data']['getProduct']['__typename']);
        $this->assertEquals('Special box', $resultArray['data']['getProduct']['name']);
        $this->assertEquals('unicorn', $resultArray['data']['getProduct']['special']);
    }

    public function testEndToEndUnionsInIterables(): void
    {
        $schema = $this->mainContainer->get(Schema::class);
        assert($schema instanceof Schema);

        $queryString = '
        query {
            getProducts2{
                __typename
                ... on SpecialProduct{
                    name
                    special
                }
            }
        }
        ';

        $result = GraphQL::executeQuery(
            $schema,
            $queryString,
        );
        $resultArray = $result->toArray(DebugFlag::RETHROW_UNSAFE_EXCEPTIONS);

        $this->assertEquals('SpecialProduct', $resultArray['data']['getProducts2'][0]['__typename']);
        $this->assertEquals('Special box', $resultArray['data']['getProducts2'][0]['name']);
        $this->assertEquals('unicorn', $resultArray['data']['getProducts2'][0]['special']);
    }

    public function testEndToEndMagicFieldWithPhpType(): void
    {
        $schema = $this->mainContainer->get(Schema::class);
        assert($schema instanceof Schema);

        $queryString = '
        query {
            contacts {
                magicContact {
                    name
                }
            }
        }
        ';

        $result = GraphQL::executeQuery(
            $schema,
            $queryString,
        );

        $this->assertSame([
            'contacts' => [
                [
                    'magicContact' => ['name' => 'foo'],
                ],
                [
                    'magicContact' => ['name' => 'foo'],
                ],
            ],
        ], $this->getSuccessResult($result));
    }

    public function testEndToEndInjectUser(): void
    {
        $container = $this->createContainer([
            AuthenticationServiceInterface::class => static function () {
                return new class implements AuthenticationServiceInterface {
                    public function isLogged(): bool
                    {
                        return true;
                    }

                    public function getUser(): object|null
                    {
                        $user = new stdClass();
                        $user->bar = 42;
                        return $user;
                    }
                };
            },
        ]);

        $schema = $container->get(Schema::class);
        assert($schema instanceof Schema);

        // Test with failWith attribute
        $queryString = '
        query {
            injectedUser
        }
        ';

        $result = GraphQL::executeQuery(
            $schema,
            $queryString,
        );

        $this->assertSame(42, $result->toArray(DebugFlag::RETHROW_UNSAFE_EXCEPTIONS)['data']['injectedUser']);
    }

    public function testEndToEndInjectUserUnauthenticated(): void
    {
        $container = $this->createContainer([
            AuthenticationServiceInterface::class => static fn() => new VoidAuthenticationService(),
        ]);

        $schema = $container->get(Schema::class);
        assert($schema instanceof Schema);

        $queryString = '
            query {
                injectedUser
            }
        ';

        $result = GraphQL::executeQuery(
            $schema,
            $queryString,
        );

        $this->assertSame('You need to be logged to access this field', $result->toArray(DebugFlag::RETHROW_UNSAFE_EXCEPTIONS)['errors'][0]['message']);
    }

    public function testInputOutputNameConflict(): void
    {
        $arrayAdapter = new ArrayAdapter();
        $arrayAdapter->setLogger(new ExceptionLogger());
        $schemaFactory = new SchemaFactory(new Psr16Cache($arrayAdapter), new BasicAutoWiringContainer(new EmptyContainer()));
        $schemaFactory->addNamespace('TheCodingMachine\\GraphQLite\\Tests\\Fixtures\\InputOutputNameConflict');

        $schema = $schemaFactory->createSchema();

        $this->expectException(CannotMapTypeException::class);
        $this->expectExceptionMessage('For parameter $inAndOut, in TheCodingMachine\\GraphQLite\\Tests\\Fixtures\\InputOutputNameConflict\\Controllers\\InAndOutController::testInAndOut, type "InAndOut" must be an input type (if you declared an input type with the name "InAndOut", make sure that there are no output type with the same name as this is forbidden by the GraphQL spec).');

        $schema->validate();
    }

    public function testNullableResult(): void
    {
        $schema = $this->mainContainer->get(Schema::class);
        assert($schema instanceof Schema);

        $queryString = '
        query {
            nullableResult {
                count
            }
        }
        ';

        $result = GraphQL::executeQuery(
            $schema,
            $queryString,
        );
        $resultArray = $result->toArray(DebugFlag::RETHROW_UNSAFE_EXCEPTIONS);
        if (isset($resultArray['errors']) || !isset($resultArray['data'])) {
            $this->fail('Expected a successful answer. Got ' . json_encode($resultArray, JSON_PRETTY_PRINT));
        }
        $this->assertNull($resultArray['data']['nullableResult']);
    }

    public function testEndToEndFieldAnnotationInProperty(): void
    {
        $schema = $this->mainContainer->get(Schema::class);
        assert($schema instanceof Schema);

        $queryString = '
        query {
            contacts {
                age
                nickName
                status
                address
            }
        }
        ';

        $result = GraphQL::executeQuery(
            $schema,
            $queryString,
        );

        $data = $this->getSuccessResult($result);

        $this->assertSame(42, $data['contacts'][0]['age']);
        $this->assertSame('foo', $data['contacts'][0]['nickName']);
        $this->assertSame('bar', $data['contacts'][0]['status']);
        $this->assertSame('foo', $data['contacts'][0]['address']);

        $queryString = '
        query {
            contacts {
                private
            }
        }
        ';

        GraphQL::executeQuery(
            $schema,
            $queryString,
        );

        $this->expectException(AccessPropertyException::class);
        $this->expectExceptionMessage("Could not get value from property 'TheCodingMachine\GraphQLite\Tests\Fixtures\Integration\Models\Contact::private'. Either make the property public or add a public getter for it like 'getPrivate' or 'isPrivate' with no required parameters");

        $queryString = '
        query {
            contacts {
                zipcode
            }
        }
        ';

        $result = GraphQL::executeQuery(
            $schema,
            $queryString,
        );

        $this->expectException(AccessPropertyException::class);
        $this->expectExceptionMessage("Could not get value from property 'TheCodingMachine\GraphQLite\Tests\Fixtures\Integration\Models\Contact::zipcode'. Either make the property public or add a public getter for it like 'getZipcode' or 'isZipcode' with no required parameters");
        $result->toArray(DebugFlag::RETHROW_INTERNAL_EXCEPTIONS);
    }

    public function testEndToEndInputAnnotations(): void
    {
        $schema = $this->mainContainer->get(Schema::class);
        assert($schema instanceof Schema);
        $queryString = '
        mutation {
            createPost(
                post: {
                    title: "foo",
                    publishedAt: "2021-01-24T00:00:00+00:00"
                    author: {
                      name: "foo",
                      birthDate: "1942-12-24T00:00:00+00:00",
                      relations: [
                        {
                            name: "bar"
                        }
                      ]
                    }
                }
            ) {
                id
                title
                publishedAt
                comment
                summary
                author {
                  name
                }
            }
            updatePost(
                id: 100,
                post: {
                    title: "bar"
                }
            ) {
                id
                title
                comment
                summary
            }
            createArticle(
                article: {
                    title: "foo",
                    comment: "some description",
                    magazine: "bar",
                    author: {
                      name: "foo",
                      birthDate: "1942-12-24T00:00:00+00:00",
                      relations: [
                        {
                            name: "bar"
                        }
                      ]
                    }
                }
            ) {
                id
                title
                comment
                summary
                magazine
                author {
                  name
                }
            }
        }
        ';

        $result = GraphQL::executeQuery(
            $schema,
            $queryString,
        );

        $this->assertSame([
            'createPost' => [
                'id' => 1,
                'title' => 'foo',
                'publishedAt' => '2021-01-24T00:00:00+00:00',
                'comment' => 'foo',
                'summary' => 'foo',
                'author' => ['name' => 'foo'],
            ],
            'updatePost' => [
                'id' => 100,
                'title' => 'bar',
                'comment' => 'bar',
                'summary' => 'foo',
            ],
            'createArticle' => [
                'id' => 2,
                'title' => 'foo',
                'comment' => 'some description',
                'summary' => 'foo',
                'magazine' => 'bar',
                'author' => ['name' => 'foo'],
            ],
        ], $this->getSuccessResult($result));
    }

    public function testEndToEndInputAnnotationIssues(): void
    {
        $schema = $this->mainContainer->get(Schema::class);
        assert($schema instanceof Schema);
        $queryString = '
        mutation {
            createPost(
                post: {
                    id: 20,
                }
            ) {
                id
            }
        }
        ';

        $result = GraphQL::executeQuery(
            $schema,
            $queryString,
        );

        $this->assertSame('Field PostInput.title of required type String! was not provided.', $result->toArray(DebugFlag::RETHROW_UNSAFE_EXCEPTIONS)['errors'][0]['message']);
        $this->assertSame('Field PostInput.publishedAt of required type DateTime! was not provided.', $result->toArray(DebugFlag::RETHROW_UNSAFE_EXCEPTIONS)['errors'][1]['message']);
        $this->assertSame('Field "id" is not defined by type "PostInput".', $result->toArray(DebugFlag::RETHROW_UNSAFE_EXCEPTIONS)['errors'][2]['message']);

        $queryString = '
        mutation {
            createArticle(
                article: {
                    id: 20,
                    publishedAt: "2021-01-24T00:00:00+00:00"
                }
            ) {
                id
                publishedAt
            }
        }
        ';

        $result = GraphQL::executeQuery(
            $schema,
            $queryString,
        );

        $this->assertSame('Field ArticleInput.title of required type String! was not provided.', $result->toArray(DebugFlag::RETHROW_UNSAFE_EXCEPTIONS)['errors'][0]['message']);
        $this->assertSame('Field "id" is not defined by type "ArticleInput".', $result->toArray(DebugFlag::RETHROW_UNSAFE_EXCEPTIONS)['errors'][1]['message']);
        $this->assertSame('Field "publishedAt" is not defined by type "ArticleInput".', $result->toArray(DebugFlag::RETHROW_UNSAFE_EXCEPTIONS)['errors'][2]['message']);

        $queryString = '
        mutation {
            updatePost(
                id: 100,
                post: {
                    title: "foo",
                    inaccessible: "foo"
                }
            ) {
                id
            }
        }
        ';

        $result = GraphQL::executeQuery(
            $schema,
            $queryString,
        );

        $this->expectException(AccessPropertyException::class);
        $this->expectExceptionMessage("Could not set value for property 'TheCodingMachine\GraphQLite\Tests\Fixtures\Integration\Models\Post::inaccessible'. Either make the property public or add a public setter for it like this: 'setInaccessible'");
        $result->toArray(DebugFlag::RETHROW_INTERNAL_EXCEPTIONS);
    }

    public function testEndToEndInputEmptyValues(): void
    {
        $schema = $this->mainContainer->get(Schema::class);
        assert($schema instanceof Schema);

        $queryString = '
        mutation {
            updatePreferences(
                preferences: {
                    id: 0,
                    options: [],
                    enabled: false,
                    name: ""
                }
            ) {
                id
                options
                enabled
                name
            }
        }
        ';

        $result = GraphQL::executeQuery(
            $schema,
            $queryString,
        );

        $this->assertSame([
            'updatePreferences' => [
                'id' => 0,
                'options' => [],
                'enabled' => false,
                'name' => '',
            ],
        ], $this->getSuccessResult($result));
    }

    public function testEndToEndInputTypeValidation(): void
    {
        $validator = new Validator();

        $container = $this->createContainer([
            InputTypeGenerator::class => static function (ContainerInterface $container) use ($validator) {
                return new InputTypeGenerator(
                    $container->get(InputTypeUtils::class),
                    $container->get(FieldsBuilder::class),
                    $validator,
                );
            },
        ]);

        $arrayAdapter = new ArrayAdapter();
        $arrayAdapter->setLogger(new ExceptionLogger());
        $schemaFactory = new SchemaFactory(new Psr16Cache($arrayAdapter), new BasicAutoWiringContainer(new EmptyContainer()));
        $schemaFactory->addNamespace('TheCodingMachine\\GraphQLite\\Tests\\Fixtures\\Integration');
        $schemaFactory->setAuthenticationService($container->get(AuthenticationServiceInterface::class));
        $schemaFactory->setAuthorizationService($container->get(AuthorizationServiceInterface::class));
        $schemaFactory->setInputTypeValidator($validator);

        $schema = $schemaFactory->createSchema();

        // Test any mutation, we just need a trigger an InputType to be resolved
        $queryString = '
            mutation {
                createArticle(
                    article: {
                        title: "Old Man and the Sea"
                    }
                ) {
                    title
                }
            }
        ';

        $this->expectException(ValidationException::class);
        $result = GraphQL::executeQuery($schema, $queryString);
        $result->toArray(DebugFlag::RETHROW_INTERNAL_EXCEPTIONS);
    }

    public function testEndToEndInputConstructor(): void
    {
        $schema = $this->mainContainer->get(Schema::class);
        assert($schema instanceof Schema);

        $queryString = '
        mutation {
            updateArticle(input: {
                magazine: "Test"
            }) {
                magazine
                summary
            }
        }
        ';

        $result = GraphQL::executeQuery(
            $schema,
            $queryString,
        );

        $data = $this->getSuccessResult($result);
        $this->assertSame('Test', $data['updateArticle']['magazine']);
        $this->assertSame('default', $data['updateArticle']['summary']);
        $queryString = '
        mutation {
            updateArticle(input: {
                magazine: "NYTimes"
            }) {
                magazine
            }
        }
        ';

        $result = GraphQL::executeQuery(
            $schema,
            $queryString,
        );

        $this->assertSame('Access denied.', $result->toArray(DebugFlag::RETHROW_UNSAFE_EXCEPTIONS)['errors'][0]['message']);
    }

    public function testEndToEndInputUndefinedValue(): void
    {
        $schema = $this->mainContainer->get(Schema::class);
        assert($schema instanceof Schema);

        $queryString = '
        mutation {
            updateArticle(input: {
                summary: "Magazine not provided"
            }) {
                magazine
                summary
                localizedTitle
            }
        }
        ';

        $result = GraphQL::executeQuery(
            $schema,
            $queryString,
        );

        $data = $this->getSuccessResult($result);
        $this->assertSame('The New Yorker', $data['updateArticle']['magazine']);
        $this->assertSame('Magazine not provided', $data['updateArticle']['summary']);
        $this->assertSame('Localized (en_US): test', $data['updateArticle']['localizedTitle']);

        $queryString = '
        mutation {
            updateArticle(input: {
                magazine: "Only magazine provided"
            }) {
                magazine
                summary
                localizedTitle(locale: "es_ES")
            }
        }
        ';

        $result = GraphQL::executeQuery(
            $schema,
            $queryString,
        );

        $data = $this->getSuccessResult($result);
        $this->assertSame('Only magazine provided', $data['updateArticle']['magazine']);
        $this->assertSame('default', $data['updateArticle']['summary']);
        $this->assertSame('Localized (es_ES): test', $data['updateArticle']['localizedTitle']);

        $queryString = '
        mutation {
            updateArticle(input: {
                magazine: null,
            }) {
                magazine
                summary
                localizedTitle(locale: null)
            }
        }
        ';

        $result = GraphQL::executeQuery(
            $schema,
            $queryString,
        );

        $data = $this->getSuccessResult($result);
        $this->assertNull($data['updateArticle']['magazine']);
        $this->assertSame('default', $data['updateArticle']['summary']);
        $this->assertSame('test', $data['updateArticle']['localizedTitle']);
    }

    public function testEndToEndInputUndefinedListValue(): void
    {
        $schema = $this->mainContainer->get(Schema::class);
        assert($schema instanceof Schema);

        // A provided list round-trips.
        $result = GraphQL::executeQuery($schema, '
        mutation {
            updateArticle(input: { tags: ["news", "tech"] }) {
                tags
            }
        }
        ');
        $data = $this->getSuccessResult($result);
        $this->assertSame(['news', 'tech'], $data['updateArticle']['tags']);

        // Same seeded default (['tech', 'news']), two inputs in one operation: omitting tags leaves it
        // untouched, while an explicit null nullifies it.
        $result = GraphQL::executeQuery($schema, '
        mutation {
            untouched: updateArticle(input: { magazine: "The Verge" }) {
                tags
            }
            nullified: updateArticle(input: { tags: null }) {
                tags
            }
        }
        ');
        $data = $this->getSuccessResult($result);
        $this->assertSame(['tech', 'news'], $data['untouched']['tags']);
        $this->assertNull($data['nullified']['tags']);
    }

    public function testEndToEndInputUndefinedOmittedValues(): void
    {
        $schema = $this->mainContainer->get(Schema::class);
        assert($schema instanceof Schema);

        $result = GraphQL::executeQuery($schema, '
        mutation {
            updateOmittable(input: {})
        }
        ');

        $this->assertSame([
            'property: undefined',
            'nullableProperty: undefined',
            'setter: undefined',
            'nullableSetter: undefined',
            'promotedParameter: undefined',
            'nullablePromotedParameter: undefined',
            'constructorParameter: undefined',
            'nullableConstructorParameter: undefined',
            'propertyWithNullableConstructorParameter: undefined',
            'nullablePropertyWithConstructorParameter: undefined',
            'propertyWithNullableSetter: undefined',
            'nullablePropertyWithSetter: undefined',
            'nullablePropertyWithNullDefault: null',
            'list: undefined',
            'nullableList: undefined',
        ], $this->getSuccessResult($result)['updateOmittable']);

        $result = GraphQL::executeQuery($schema, '
        query {
            omittableArguments
        }
        ');

        $this->assertSame([
            'argument: undefined',
            'nullableArgument: undefined',
            'list: undefined',
        ], $this->getSuccessResult($result)['omittableArguments']);

        $result = GraphQL::executeQuery($schema, '
        query {
            omittableFactory(value: {})
        }
        ');

        $this->assertSame([
            'value: undefined',
            'nullableValue: undefined',
        ], $this->getSuccessResult($result)['omittableFactory']);
    }

    public function testArgumentWithNonNullDefaultIsNonNull(): void
    {
        $schema = $this->mainContainer->get(Schema::class);
        assert($schema instanceof Schema);

        $field = $schema->getQueryType()->getField('pageWithDefaults');
        $this->assertSame('Int!', $field->getArg('limit')->getType()->toString());
        $this->assertSame(25, $field->getArg('limit')->defaultValue);
        $this->assertSame('Int', $field->getArg('page')->getType()->toString());

        $result = GraphQL::executeQuery($schema, 'query { pageWithDefaults }');
        $this->assertSame('limit: 25, page: 1', $this->getSuccessResult($result)['pageWithDefaults']);

        $result = GraphQL::executeQuery($schema, 'query { pageWithDefaults(limit: 5, page: null) }');
        $this->assertSame('limit: 5, page: null', $this->getSuccessResult($result)['pageWithDefaults']);

        $result = GraphQL::executeQuery($schema, 'query ($limit: Int) { pageWithDefaults(limit: $limit) }');
        $this->assertSame('limit: 25, page: 1', $this->getSuccessResult($result)['pageWithDefaults']);

        $result = GraphQL::executeQuery($schema, 'query ($limit: Int) { pageWithDefaults(limit: $limit) }', variableValues: ['limit' => 7]);
        $this->assertSame('limit: 7, page: 1', $this->getSuccessResult($result)['pageWithDefaults']);

        $result = GraphQL::executeQuery($schema, 'query { pageWithDefaults(limit: null) }');
        $this->assertNull($result->data);
        $this->assertSame('Expected value of type "Int!", found null.', $result->errors[0]->getMessage());

        $result = GraphQL::executeQuery($schema, 'query ($limit: Int) { pageWithDefaults(limit: $limit) }', variableValues: ['limit' => null]);
        $this->assertNull($result->data);
        $this->assertSame('Argument "limit" of non-null type "Int!" must not be null.', $result->errors[0]->getMessage());
    }

    public function testEndToEndInputUndefinedProvidedValues(): void
    {
        $schema = $this->mainContainer->get(Schema::class);
        assert($schema instanceof Schema);

        $result = GraphQL::executeQuery($schema, '
        mutation {
            updateOmittable(input: {
                property: 1,
                nullableProperty: 2,
                setter: 3,
                nullableSetter: 4,
                promotedParameter: 5,
                nullablePromotedParameter: 6,
                constructorParameter: 7,
                nullableConstructorParameter: 8,
                propertyWithNullableConstructorParameter: 9,
                nullablePropertyWithConstructorParameter: 10,
                propertyWithNullableSetter: 11,
                nullablePropertyWithSetter: 12,
                nullablePropertyWithNullDefault: 16,
                list: [13, 14],
                nullableList: [15],
            })
        }
        ');

        $this->assertSame([
            'property: 1',
            'nullableProperty: 2',
            'setter: 3',
            'nullableSetter: 4',
            'promotedParameter: 5',
            'nullablePromotedParameter: 6',
            'constructorParameter: 7',
            'nullableConstructorParameter: 8',
            'propertyWithNullableConstructorParameter: 9',
            'nullablePropertyWithConstructorParameter: 10',
            'propertyWithNullableSetter: 11',
            'nullablePropertyWithSetter: 12',
            'nullablePropertyWithNullDefault: 16',
            'list: [13,14]',
            'nullableList: [15]',
        ], $this->getSuccessResult($result)['updateOmittable']);

        $result = GraphQL::executeQuery($schema, '
        query {
            omittableArguments(argument: 1, nullableArgument: 2, list: [3])
        }
        ');

        $this->assertSame([
            'argument: 1',
            'nullableArgument: 2',
            'list: [3]',
        ], $this->getSuccessResult($result)['omittableArguments']);

        $result = GraphQL::executeQuery($schema, '
        query {
            omittableFactory(value: { value: 1, nullableValue: 2 })
        }
        ');

        $this->assertSame([
            'value: 1',
            'nullableValue: 2',
        ], $this->getSuccessResult($result)['omittableFactory']);
    }

    public function testEndToEndInputUndefinedNullableAcceptsNull(): void
    {
        $schema = $this->mainContainer->get(Schema::class);
        assert($schema instanceof Schema);

        $result = GraphQL::executeQuery($schema, '
        mutation {
            updateOmittable(input: {
                nullableProperty: null,
                nullableSetter: null,
                nullablePromotedParameter: null,
                nullableConstructorParameter: null,
                propertyWithNullableConstructorParameter: null,
                propertyWithNullableSetter: null,
                nullableList: null,
            })
        }
        ');

        // The constructor parameter and setter that accept null for a non-nullable property normalize it to 0.
        $this->assertSame([
            'property: undefined',
            'nullableProperty: null',
            'setter: undefined',
            'nullableSetter: null',
            'promotedParameter: undefined',
            'nullablePromotedParameter: null',
            'constructorParameter: undefined',
            'nullableConstructorParameter: null',
            'propertyWithNullableConstructorParameter: 0',
            'nullablePropertyWithConstructorParameter: undefined',
            'propertyWithNullableSetter: 0',
            'nullablePropertyWithSetter: undefined',
            'nullablePropertyWithNullDefault: null',
            'list: undefined',
            'nullableList: null',
        ], $this->getSuccessResult($result)['updateOmittable']);

        $result = GraphQL::executeQuery($schema, '
        mutation {
            updateOmittableList(inputs: [
                { propertyWithNullableConstructorParameter: null },
                { propertyWithNullableSetter: null },
            ])
        }
        ');

        $data = $this->getSuccessResult($result)['updateOmittableList'];
        $this->assertContains('propertyWithNullableConstructorParameter: 0', $data);
        $this->assertContains('propertyWithNullableSetter: 0', $data);

        $result = GraphQL::executeQuery($schema, '
        query {
            omittableArguments(nullableArgument: null)
        }
        ');

        $this->assertSame([
            'argument: undefined',
            'nullableArgument: null',
            'list: undefined',
        ], $this->getSuccessResult($result)['omittableArguments']);

        $result = GraphQL::executeQuery($schema, '
        query {
            omittableFactory(value: { nullableValue: null })
        }
        ');

        $this->assertSame([
            'value: undefined',
            'nullableValue: null',
        ], $this->getSuccessResult($result)['omittableFactory']);
    }

    /** @return iterable<string, array{string, string}> */
    public static function undefinedRefusesNullProvider(): iterable
    {
        $fields = [
            'property',
            'setter',
            'promotedParameter',
            'constructorParameter',
            'nullablePropertyWithConstructorParameter',
            'nullablePropertyWithSetter',
            'list',
        ];
        foreach ($fields as $field) {
            yield 'input field ' . $field => ['mutation { updateOmittable(input: { ' . $field . ': null }) }', $field];
        }

        yield 'input field without a default' => ['mutation { updateOmittableWithoutDefault(input: { property: null }) }', 'property'];

        foreach (['updateOmittableProperties', 'updateOmittableMagicSetter'] as $mutation) {
            foreach (['property', 'propertyWithoutDefault'] as $field) {
                yield $mutation . ' field ' . $field => ['mutation { ' . $mutation . '(input: { ' . $field . ': null }) }', $field];
            }
        }

        yield 'input field in a list' =>['mutation { updateOmittableList(inputs: [{ property: 1 }, { property: null }]) }', 'property'];
        yield 'factory parameter' => ['query { omittableFactory(value: { value: null }) }', 'value'];

        foreach (['argument', 'list'] as $argument) {
            yield 'argument ' . $argument => ['query { omittableArguments(' . $argument . ': null) }', $argument];
        }

        yield 'variable' => ['mutation($value: Int) { updateOmittable(input: { property: $value }) }', 'property'];
        yield 'argument variable' => ['query($value: Int) { omittableArguments(argument: $value) }', 'argument'];
    }

    #[DataProvider('undefinedRefusesNullProvider')]
    public function testEndToEndInputUndefinedRefusesNull(string $queryString, string $name): void
    {
        $schema = $this->mainContainer->get(Schema::class);
        assert($schema instanceof Schema);

        $result = GraphQL::executeQuery($schema, $queryString, variableValues: ['value' => null]);

        // Unsafe exceptions, such as a TypeError from assigning null, are rethrown here.
        $errors = $result->toArray(DebugFlag::RETHROW_UNSAFE_EXCEPTIONS)['errors'];
        $this->assertCount(1, $errors);
        $this->assertSame("Argument '" . $name . "' may be omitted but cannot be null", $errors[0]['message']);
    }

    public function testEndToEndInputUndefinedVariables(): void
    {
        $schema = $this->mainContainer->get(Schema::class);
        assert($schema instanceof Schema);

        $mutation = 'mutation($value: Int) { updateOmittable(input: { property: $value, nullableProperty: $value }) }';
        $query = 'query($value: Int) { omittableArguments(argument: $value, nullableArgument: $value) }';

        // A variable that isn't provided leaves the field or argument omitted
        $data = $this->getSuccessResult(GraphQL::executeQuery($schema, $mutation, variableValues: []))['updateOmittable'];
        $this->assertContains('property: undefined', $data);
        $this->assertContains('nullableProperty: undefined', $data);

        $data = $this->getSuccessResult(GraphQL::executeQuery($schema, $query, variableValues: []))['omittableArguments'];
        $this->assertContains('argument: undefined', $data);
        $this->assertContains('nullableArgument: undefined', $data);

        // A variable provided as null is an explicit null, which only `T|null|Undefined` accepts
        $result = GraphQL::executeQuery(
            $schema,
            'mutation($value: Int) { updateOmittable(input: { nullableProperty: $value }) }',
            variableValues: ['value' => null],
        );
        $this->assertContains('nullableProperty: null', $this->getSuccessResult($result)['updateOmittable']);

        $result = GraphQL::executeQuery(
            $schema,
            'query($value: Int) { omittableArguments(nullableArgument: $value) }',
            variableValues: ['value' => null],
        );
        $this->assertContains('nullableArgument: null', $this->getSuccessResult($result)['omittableArguments']);

        foreach ([[$mutation, 'property'], [$query, 'argument']] as [$queryString, $name]) {
            $errors = GraphQL::executeQuery($schema, $queryString, variableValues: ['value' => null])
                ->toArray(DebugFlag::RETHROW_UNSAFE_EXCEPTIONS)['errors'];
            $this->assertCount(1, $errors);
            $this->assertSame("Argument '" . $name . "' may be omitted but cannot be null", $errors[0]['message']);
        }
    }

    public function testEndToEndInputUndefinedFactoryDescriptions(): void
    {
        $schema = $this->mainContainer->get(Schema::class);
        assert($schema instanceof Schema);

        $inputType = Type::getNamedType($schema->getQueryType()->getField('omittableFactory')->getArg('value')->getType());
        assert($inputType instanceof InputObjectType);

        $this->assertSame('- May be omitted; null is not accepted.', $inputType->getField('value')->description);
        $this->assertSame('- May be omitted; null is accepted.', $inputType->getField('nullableValue')->description);
    }

    public function testEndToEndInputUndefinedWithoutDefault(): void
    {
        $schema = $this->mainContainer->get(Schema::class);
        assert($schema instanceof Schema);

        // Undefined is not a GraphQL default, so none is printed, not even `null` for the nullable fields.
        $inputType = $schema->getType('OmittableWithoutDefaultInput');
        assert($inputType instanceof InputObjectType);
        foreach ($inputType->getFields() as $field) {
            $this->assertFalse($field->defaultValueExists(), $field->name);
        }

        $result = GraphQL::executeQuery($schema, '
        mutation {
            updateOmittableWithoutDefault(input: {})
        }
        ');

        $this->assertSame([
            'property: undefined',
            'nullableProperty: undefined',
            'docBlockProperty: undefined',
            'nullablePromotedParameter: undefined',
            'nullableConstructorParameter: undefined',
            'nullablePropertyWithSetter: undefined',
            'nullableSetter: undefined',
            // A property the constructor assigned keeps that value, so a readonly one isn't assigned twice
            'assignedInConstructor: 10',
            'docBlockAssignedInConstructor: 11',
            'readonlyAssignedInConstructor: undefined',
        ], $this->getSuccessResult($result)['updateOmittableWithoutDefault']);

        $result = GraphQL::executeQuery($schema, '
        mutation {
            updateOmittableWithoutDefault(input: {
                nullableProperty: null,
                docBlockProperty: null,
                nullablePromotedParameter: null,
                nullableConstructorParameter: null,
                nullablePropertyWithSetter: null,
                nullableSetter: null,
            })
        }
        ');

        $this->assertSame([
            'property: undefined',
            'nullableProperty: null',
            'docBlockProperty: null',
            'nullablePromotedParameter: null',
            'nullableConstructorParameter: null',
            'nullablePropertyWithSetter: null',
            'nullableSetter: null',
            'assignedInConstructor: 10',
            'docBlockAssignedInConstructor: 11',
            'readonlyAssignedInConstructor: undefined',
        ], $this->getSuccessResult($result)['updateOmittableWithoutDefault']);

        $result = GraphQL::executeQuery($schema, '
        mutation {
            updateOmittableWithoutDefault(input: {
                property: 1,
                nullableProperty: 2,
                docBlockProperty: 3,
                nullablePromotedParameter: 4,
                nullableConstructorParameter: 5,
                nullablePropertyWithSetter: 6,
                nullableSetter: 7,
                assignedInConstructor: 8,
                docBlockAssignedInConstructor: 9,
            })
        }
        ');

        $this->assertSame([
            'property: 1',
            'nullableProperty: 2',
            'docBlockProperty: 3',
            'nullablePromotedParameter: 4',
            'nullableConstructorParameter: 5',
            'nullablePropertyWithSetter: 6',
            'nullableSetter: 7',
            'assignedInConstructor: 8',
            'docBlockAssignedInConstructor: 9',
            'readonlyAssignedInConstructor: undefined',
        ], $this->getSuccessResult($result)['updateOmittableWithoutDefault']);
    }

    /** @return iterable<string, array{string, string}> */
    public static function undefinedWithoutConstructorProvider(): iterable
    {
        yield 'public properties' => ['OmittablePropertiesInput', 'updateOmittableProperties'];
        yield 'magic setter' => ['OmittableMagicSetterInput', 'updateOmittableMagicSetter'];
    }

    #[DataProvider('undefinedWithoutConstructorProvider')]
    public function testEndToEndInputUndefinedWithoutConstructor(string $typeName, string $mutation): void
    {
        $schema = $this->mainContainer->get(Schema::class);
        assert($schema instanceof Schema);

        // Undefined is not a GraphQL default, so none is printed, not even `null` for the nullable fields.
        $inputType = $schema->getType($typeName);
        assert($inputType instanceof InputObjectType);
        foreach ($inputType->getFields() as $field) {
            $this->assertFalse($field->defaultValueExists(), $field->name);
        }
        $this->assertStringNotContainsString('=', SchemaPrinter::printType($inputType));

        $result = GraphQL::executeQuery($schema, 'mutation { ' . $mutation . '(input: {}) }');

        $this->assertSame([
            'property: undefined',
            'nullableProperty: undefined',
            'propertyWithoutDefault: undefined',
            'nullablePropertyWithoutDefault: undefined',
        ], $this->getSuccessResult($result)[$mutation]);

        $result = GraphQL::executeQuery($schema, 'mutation {
            ' . $mutation . '(input: { property: 1, nullableProperty: 2, propertyWithoutDefault: 3, nullablePropertyWithoutDefault: 4 })
        }');

        $this->assertSame([
            'property: 1',
            'nullableProperty: 2',
            'propertyWithoutDefault: 3',
            'nullablePropertyWithoutDefault: 4',
        ], $this->getSuccessResult($result)[$mutation]);

        $result = GraphQL::executeQuery($schema, 'mutation {
            ' . $mutation . '(input: { nullableProperty: null, nullablePropertyWithoutDefault: null })
        }');

        $this->assertSame([
            'property: undefined',
            'nullableProperty: null',
            'propertyWithoutDefault: undefined',
            'nullablePropertyWithoutDefault: null',
        ], $this->getSuccessResult($result)[$mutation]);
    }

    public function testEndToEndSchemaIsPrintable(): void
    {
        $this->expectNotToPerformAssertions();

        $schema = $this->mainContainer->get(Schema::class);
        assert($schema instanceof Schema);

        // This may fail if, for example, a default value is not serializable. This is the case with
        // values like Undefined::VALUE, for example, so this test guards us from such cases.
        SchemaPrinter::doPrint($schema);
    }

    public function testEndToEndSetterWithSecurity(): void
    {
        $container = $this->createContainer([
            AuthenticationServiceInterface::class => static function () {
                return new class implements AuthenticationServiceInterface {
                    public function isLogged(): bool
                    {
                        return true;
                    }

                    public function getUser(): object|null
                    {
                        $user = new stdClass();
                        $user->bar = 42;
                        return $user;
                    }
                };
            },
            AuthorizationServiceInterface::class => static function () {
                return new class implements AuthorizationServiceInterface {
                    public function isAllowed(string $right, $subject = null): bool
                    {
                        return $right === 'CAN_SET_SECRET' || $right === 'CAN_SEE_SECRET';
                    }
                };
            },

        ]);

        $schema = $container->get(Schema::class);
        assert($schema instanceof Schema);

        $queryString = '
        query {
            trickyProduct {
                conditionalSecret(key: 1234)
            }
        }
        ';

        $result = GraphQL::executeQuery(
            $schema,
            $queryString,
        );

        $data = $this->getSuccessResult($result);
        $this->assertSame('preset{secret}', $data['trickyProduct']['conditionalSecret']);
        $queryString = '
        mutation {
            updateTrickyProduct(
                product: {
                    name: "secret product"
                    price: 12.22
                    multi: 11
                    secret: "123"
                    conditionalSecret: "actually{secret}"
                }
            ) {
                name
                price
                multi
                conditionalSecret(key: 1234)
            }
        }
        ';

        $result = GraphQL::executeQuery(
            $schema,
            $queryString,
        );

        $data = $this->getSuccessResult($result);
        $this->assertSame('actually{secret}', $data['updateTrickyProduct']['conditionalSecret']);
        $this->assertSame('secret product foo', $data['updateTrickyProduct']['name']);
        $this->assertSame(12.22, $data['updateTrickyProduct']['price']);
        $this->assertSame(11.0, $data['updateTrickyProduct']['multi']);

        $queryString = '
        query {
            trickyProduct {
                name
                price
                multi
                secret
            }
        }
        ';

        $result = GraphQL::executeQuery(
            $schema,
            $queryString,
        );

        $data = $this->getSuccessResult($result);
        $this->assertSame('Special box', $data['trickyProduct']['name']);
        $this->assertSame(11.99, $data['trickyProduct']['price']);
        $this->assertSame('hello', $data['trickyProduct']['secret']);
        $this->assertSame(11.11, $data['trickyProduct']['multi']);

        $queryString = '
        mutation {
            createTrickyProduct(
                product: {
                    name: "Special"
                    price: 11.99
                    secret: "1234"
                    conditionalSecret: "actually{secret}"
                }
            ) {
                name
                price
            }
        }
        ';

        $result = GraphQL::executeQuery(
            $schema,
            $queryString,
        );

        $data = $this->getSuccessResult($result);
        $this->assertSame('Special foo', $data['createTrickyProduct']['name']);
        $this->assertSame(11.99, $data['createTrickyProduct']['price']);
    }

    public function testEndToEndSetterWithSecurityError(): void
    {
        $container = $this->createContainer([
            AuthenticationServiceInterface::class => static function () {
                return new class implements AuthenticationServiceInterface {
                    public function isLogged(): bool
                    {
                        return true;
                    }

                    public function getUser(): object|null
                    {
                        $user = new stdClass();
                        $user->bar = 42;
                        return $user;
                    }
                };
            },
            AuthorizationServiceInterface::class => static function () {
                return new class implements AuthorizationServiceInterface {
                    public function isAllowed(string $right, $subject = null): bool
                    {
                        return $right === 'CAN_SET_SECRET' || $right === 'CAN_SEE_SECRET';
                    }
                };
            },

        ]);
        $schema = $container->get(Schema::class);
        assert($schema instanceof Schema);

        // try getConditionalSecret with wrong key
        $queryString = '
        query {
            trickyProduct {
                conditionalSecret(key: 12345)
            }
        }
        ';

        $result = GraphQL::executeQuery(
            $schema,
            $queryString,
        );

        $this->assertSame('Access denied.', $result->toArray(DebugFlag::RETHROW_UNSAFE_EXCEPTIONS)['errors'][0]['message']);

        // try setConditionalSecret with wrong secret
        $queryString = '
        mutation {
            updateTrickyProduct(
                product: {
                    name: "secret product"
                    price: 12.22
                    multi: 11
                    secret: "123"
                    conditionalSecret: "actually{notsosecret}"
                }
            ) {
                name
                price
                conditionalSecret(key: 1234)
            }
        }
        ';

        $result = GraphQL::executeQuery(
            $schema,
            $queryString,
        );

        $this->assertSame('Access denied.', $result->toArray(DebugFlag::RETHROW_UNSAFE_EXCEPTIONS)['errors'][0]['message']);

        $container = $this->createContainer([
            AuthenticationServiceInterface::class => static function () {
                return new class implements AuthenticationServiceInterface {
                    public function isLogged(): bool
                    {
                        return true;
                    }

                    public function getUser(): object|null
                    {
                        $user = new stdClass();
                        $user->bar = 42;
                        return $user;
                    }
                };
            },
            AuthorizationServiceInterface::class => static function () {
                return new class implements AuthorizationServiceInterface {
                    public function isAllowed(string $right, $subject = null): bool
                    {
                        return false;
                    }
                };
            },

        ]);
        $schema = $container->get(Schema::class);
        assert($schema instanceof Schema);

        // try getSecret with sufficient rights
        $queryString = '
        query {
            trickyProduct {
                name
                price
                secret
            }
        }
        ';

        $result = GraphQL::executeQuery(
            $schema,
            $queryString,
        );

        $this->assertSame('You do not have sufficient rights to access this field', $result->toArray(DebugFlag::RETHROW_UNSAFE_EXCEPTIONS)['errors'][0]['message']);

        // try setSecret with sufficient rights
        $queryString = '
        mutation {
            updateTrickyProduct(
                product: {
                    name: "secret product"
                    price: 12.22
                    multi: 11
                    secret: "123"
                    conditionalSecret: "actually{secret}"
                }
            ) {
                name
                price
                conditionalSecret(key: 1234)
            }
        }
        ';

        $result = GraphQL::executeQuery(
            $schema,
            $queryString,
        );
        $this->assertSame('You do not have sufficient rights to access this field', $result->toArray(DebugFlag::RETHROW_UNSAFE_EXCEPTIONS)['errors'][0]['message']);
        $container = $this->createContainer([
            AuthenticationServiceInterface::class => static function () {
                return new class implements AuthenticationServiceInterface {
                    public function isLogged(): bool
                    {
                        return true;
                    }

                    public function getUser(): object|null
                    {
                        $user = new stdClass();
                        $user->bar = 43;
                        return $user;
                    }
                };
            },
            AuthorizationServiceInterface::class => static function () {
                return new class implements AuthorizationServiceInterface {
                    public function isAllowed(string $right, $subject = null): bool
                    {
                        return $right === 'CAN_SET_SECRET' || $right === 'CAN_SEE_SECRET';
                    }
                };
            },
        ]);
        $schema = $container->get(Schema::class);

        // set conditionalSecret with wrong user
        $result = GraphQL::executeQuery(
            $schema,
            $queryString,
        );
        $this->assertSame('Access denied.', $result->toArray(DebugFlag::RETHROW_UNSAFE_EXCEPTIONS)['errors'][0]['message']);
    }

    public function testCircularInput(): void
    {
        $arrayAdapter = new ArrayAdapter();
        $arrayAdapter->setLogger(new ExceptionLogger());
        $schemaFactory = new SchemaFactory(new Psr16Cache($arrayAdapter), new BasicAutoWiringContainer(new EmptyContainer()));
        $schemaFactory->addNamespace('TheCodingMachine\\GraphQLite\\Tests\\Fixtures\\CircularInputReference');

        $schema = $schemaFactory->createSchema();

        $errors = $schema->validate();
        $this->assertSame([], $errors);
    }

    public function testArrayInput(): void
    {
        $container = $this->createContainer([
            AuthenticationServiceInterface::class => static function () {
                return new class implements AuthenticationServiceInterface {
                    public function isLogged(): bool
                    {
                        return true;
                    }

                    public function getUser(): object|null
                    {
                        $user = new stdClass();
                        $user->bar = 42;
                        return $user;
                    }
                };
            },
            AuthorizationServiceInterface::class => static function () {
                return new class implements AuthorizationServiceInterface {
                    public function isAllowed(string $right, $subject = null): bool
                    {
                        return $right === 'CAN_SET_SECRET' || $right === 'CAN_SEE_SECRET';
                    }
                };
            },

        ]);

        $schema = $container->get(Schema::class);

        $queryString = '
        mutation {
            updateTrickyProduct(
                product: {
                    name: "fooby"
                    price: 12.22
                    multi: 11
                    secret: "123"
                    conditionalSecret: "actually{secret}"
                    list: ["graph", "ql"]
                }
            ) {
                list
            }
        }
        ';

        $result = GraphQL::executeQuery(
            $schema,
            $queryString,
        );

        $data = $this->getSuccessResult($result);
        $this->assertSame(['graph', 'ql'], $data['updateTrickyProduct']['list']);
    }

    public function testEndToEndVoidResult(): void
    {
        $schema = $this->mainContainer->get(Schema::class);
        assert($schema instanceof Schema);

        $gql = '
            mutation($id: ID!) {
                deleteButton(id: $id)
            }
        ';

        $result = GraphQL::executeQuery(
            $schema,
            $gql,
            variableValues: [
                'id' => 123,
            ],
        );

        self::assertSame([
            'deleteButton' => null,
        ], $this->getSuccessResult($result));
    }

    public function testEndToEndSubscription(): void
    {
        $schema = $this->mainContainer->get(Schema::class);
        assert($schema instanceof Schema);
        $queryString = '
        subscription {
          contactAdded  {
            nickName
            age
          }
        }
        ';

        $result = GraphQL::executeQuery($schema, $queryString);

        $this->assertSame([
            'contactAdded' => [
                'nickName' => 'foo',
                'age' => 42,
            ],
        ], $this->getSuccessResult($result));
    }

    public function testEndToEndSubscriptionWithInput(): void
    {
        $schema = $this->mainContainer->get(Schema::class);
        assert($schema instanceof Schema);
        $queryString = '
        subscription {
          contactAddedWithFilter(
            contact: {
                name: "foo",
                birthDate: "1942-12-24T00:00:00+00:00",
                relations: [
                    {
                        name: "bar"
                    }
                ]
            }
          ) {
            name,
            birthDate,
            relations {
              name
            }
          }
        }
        ';

        $result = GraphQL::executeQuery(
            $schema,
            $queryString,
        );

        $this->assertSame([
            'contactAddedWithFilter' => null,
        ], $this->getSuccessResult($result));
    }

    public function testPrefetchingOfSameTypeInDifferentNestingLevels(): void
    {
        $schema = $this->mainContainer->get(Schema::class);
        assert($schema instanceof Schema);

        $schema->assertValid();

        $queryString = '
        query {
            blogs {
                id
                subBlogs {
                    id
                    posts {
                        title
                        comments {
                            text
                        }
                    }
                }
                author {
                    email
                }
                posts {
                    title
                    comments {
                        text
                    }
                }
            }
        }
        ';

        $result = GraphQL::executeQuery(
            $schema,
            $queryString,
            null,
            new Context(),
        );

        $this->assertSame([
            'blogs' => [
                [
                    'id' => '1',
                    'subBlogs' => [
                        [
                            'id' => '10',
                            'posts' => [
                                [
                                    'title' => 'post-10.1',
                                    'comments' => [
                                        ['text' => 'comment for post-10.1'],
                                    ],
                                ],
                                [
                                    'title' => 'post-10.2',
                                    'comments' => [
                                        ['text' => 'comment for post-10.2'],
                                    ],
                                ],
                            ],
                        ],
                    ],
                    'author' => [
                        'email' => 'author@graphqlite',
                    ],
                    'posts' => [
                        [
                            'title' => 'post-1.1',
                            'comments' => [
                                ['text' => 'comment for post-1.1'],
                            ],
                        ],
                        [
                            'title' => 'post-1.2',
                            'comments' => [
                                ['text' => 'comment for post-1.2'],
                            ],
                        ],
                    ],
                ],
                [
                    'id' => '2',
                    'subBlogs' => [
                        [
                            'id' => '20',
                            'posts' => [
                                [
                                    'title' => 'post-20.1',
                                    'comments' => [
                                        ['text' => 'comment for post-20.1'],
                                    ],
                                ],
                                [
                                    'title' => 'post-20.2',
                                    'comments' => [
                                        ['text' => 'comment for post-20.2'],
                                    ],
                                ],
                            ],
                        ],
                    ],
                    'author' => [
                        'email' => 'author@graphqlite',
                    ],
                    'posts' => [
                        [
                            'title' => 'post-2.1',
                            'comments' => [
                                ['text' => 'comment for post-2.1'],
                            ],
                        ],
                        [
                            'title' => 'post-2.2',
                            'comments' => [
                                ['text' => 'comment for post-2.2'],
                            ],
                        ],
                    ],
                ],
            ],
        ], $this->getSuccessResult($result));
    }
}

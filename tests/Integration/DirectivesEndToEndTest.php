<?php

declare(strict_types=1);

namespace TheCodingMachine\GraphQLite\Tests\Integration;

use GraphQL\GraphQL;
use GraphQL\Language\AST\DirectiveNode;
use GraphQL\Type\Definition\EnumType;
use GraphQL\Type\Definition\InputObjectType;
use GraphQL\Type\Definition\ObjectType;
use GraphQL\Type\Introspection;
use GraphQL\Utils\SchemaPrinter;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Cache\Psr16Cache;
use TheCodingMachine\GraphQLite\Containers\BasicAutoWiringContainer;
use TheCodingMachine\GraphQLite\Containers\EmptyContainer;
use TheCodingMachine\GraphQLite\Directives\Exceptions\InvalidDirectiveException;
use TheCodingMachine\GraphQLite\Schema;
use TheCodingMachine\GraphQLite\SchemaFactory;

use function array_filter;
use function assert;
use function count;
use function is_array;

/**
 * End-to-end custom directives: builds a schema from the `DirectivesIntegration` fixtures and checks
 * definitions (SDL/introspection), runtime behavior, and applications on each element's AST node.
 * webonyx's SchemaPrinter doesn't render applications, so those are checked via `astNode->directives`.
 */
final class DirectivesEndToEndTest extends TestCase
{
    private function buildSchema(string $fixtures = 'DirectivesIntegration'): Schema
    {
        $cache = new Psr16Cache(new ArrayAdapter());
        $factory = new SchemaFactory($cache, new BasicAutoWiringContainer(new EmptyContainer()));
        $factory->prodMode();
        $factory->addNamespace('TheCodingMachine\\GraphQLite\\Tests\\Fixtures\\' . $fixtures);

        return $factory->createSchema();
    }

    public function testSchemaPrintsDirectiveDefinitions(): void
    {
        $schema = $this->buildSchema();
        $sdl = SchemaPrinter::doPrint($schema);

        $this->assertStringContainsString('directive @uppercase on FIELD_DEFINITION', $sdl);
        $this->assertStringContainsString('Marks a field for audit-log tracking.', $sdl);
        $this->assertStringContainsString('directive @audit(reason: String!) repeatable on FIELD_DEFINITION', $sdl);
        $this->assertStringContainsString('directive @tagged(name: String!) on OBJECT', $sdl);
        $this->assertStringContainsString('directive @sanitized on INPUT_FIELD_DEFINITION', $sdl);
        $this->assertStringContainsString('Marks an input with a schema version for backwards-compat tracking.', $sdl);
        $this->assertStringContainsString('directive @versioned(version: Int!) on INPUT_OBJECT', $sdl);

        // @oneOf is webonyx's: printed from the isOneOf flag, not re-declared in the custom list.
        $this->assertStringNotContainsString('directive @oneOf ', $sdl);
        $this->assertStringContainsString('input OneOfLookupInput @oneOf', $sdl);
    }

    public function testIntrospectionExposesEveryDirective(): void
    {
        $schema = $this->buildSchema();

        $result = GraphQL::executeQuery($schema, Introspection::getIntrospectionQuery())->toArray();
        $this->assertArrayNotHasKey('errors', $result);

        $directives = $result['data']['__schema']['directives'];
        assert(is_array($directives));

        $names = [];
        foreach ($directives as $directive) {
            $names[] = $directive['name'];
        }

        // Built-ins present alongside custom directives.
        $this->assertContains('skip', $names);
        $this->assertContains('include', $names);
        $this->assertContains('deprecated', $names);

        $this->assertContains('uppercase', $names);
        $this->assertContains('audit', $names);
        $this->assertContains('tagged', $names);
        $this->assertContains('versioned', $names);
        $this->assertContains('sanitized', $names);
    }

    public function testFieldDirectiveWrapsResolver(): void
    {
        $schema = $this->buildSchema();

        $result = GraphQL::executeQuery($schema, '{ tagline }')->toArray();
        $this->assertArrayNotHasKey('errors', $result);
        $this->assertSame('HELLO WORLD', $result['data']['tagline']);
    }

    public function testInputObjectFieldsResolveWithDirectiveAttached(): void
    {
        $schema = $this->buildSchema();

        $result = GraphQL::executeQuery(
            $schema,
            '{ findWidget(lookup: { sku: "abc" }) { label } }',
        )->toArray();

        $this->assertArrayNotHasKey('errors', $result);
        // getLabel() carries @uppercase.
        $this->assertSame('ABC', $result['data']['findWidget']['label']);
    }

    public function testFieldDirectiveUppercasesMixedCaseValue(): void
    {
        $schema = $this->buildSchema();

        $result = GraphQL::executeQuery(
            $schema,
            '{ findWidget(lookup: { sku: "MixedCase" }) { label } }',
        )->toArray();

        $this->assertArrayNotHasKey('errors', $result);
        $this->assertSame('MIXEDCASE', $result['data']['findWidget']['label']);
    }

    public function testRepeatableDirectiveAttachesOncePerUsageToFieldAst(): void
    {
        $widget = $this->buildSchema()->getType('Widget');
        assert($widget instanceof ObjectType);

        $astNode = $widget->getField('label')->astNode;
        $this->assertNotNull($astNode);

        $names = [];
        foreach ($astNode->directives as $directive) {
            $names[] = $directive->name->value;
        }

        // @uppercase once, repeatable @audit twice.
        $this->assertContains('uppercase', $names);
        $this->assertSame(2, count(array_filter($names, static fn (string $name) => $name === 'audit')));
    }

    public function testMetadataDirectivesAttachToTheirElementsAst(): void
    {
        $schema = $this->buildSchema();

        // Applications land on each element's AST node, though the printer omits them.
        $widget = $schema->getType('Widget');
        assert($widget instanceof ObjectType);
        $this->assertSame(['tagged' => ['name' => 'primary']], self::astDirectives($widget->astNode?->directives ?? []));

        $lookup = $schema->getType('WidgetLookupInput');
        assert($lookup instanceof InputObjectType);
        $this->assertSame(['versioned' => ['version' => '2']], self::astDirectives($lookup->astNode?->directives ?? []));

        $sku = $lookup->getField('sku')->astNode;
        $this->assertNotNull($sku);
        $this->assertSame(['sanitized' => []], self::astDirectives($sku->directives));
    }

    public function testOneOfInputEnforcesExactlyOneField(): void
    {
        $schema = $this->buildSchema();

        // One field resolves; @uppercase still applies to the label.
        $ok = GraphQL::executeQuery($schema, '{ findOneOf(lookup: { sku: "widget-1" }) { label } }')->toArray();
        $this->assertArrayNotHasKey('errors', $ok);
        $this->assertSame('WIDGET-1', $ok['data']['findOneOf']['label']);

        // Two fields violates @oneOf.
        $both = GraphQL::executeQuery($schema, '{ findOneOf(lookup: { sku: "a", id: 1 }) { label } }')->toArray();
        $this->assertArrayHasKey('errors', $both);
        $this->assertStringContainsString('exactly one field', $both['errors'][0]['message']);

        // Zero fields also violates @oneOf.
        $none = GraphQL::executeQuery($schema, '{ findOneOf(lookup: {}) { label } }')->toArray();
        $this->assertArrayHasKey('errors', $none);
    }

    public function testSchemaPrintsEnumDirectiveDefinitions(): void
    {
        $sdl = SchemaPrinter::doPrint($this->buildSchema());

        $this->assertStringContainsString('directive @palette(name: String!) on ENUM', $sdl);
        $this->assertStringContainsString('directive @summarized(text: String!) on ENUM', $sdl);
        $this->assertStringContainsString('directive @legacy on ENUM_VALUE', $sdl);
        $this->assertStringContainsString('directive @annotated(text: String!) on ENUM_VALUE', $sdl);

        // #[Deprecated] on a case shows through webonyx's own deprecationReason.
        $this->assertStringContainsString('Small @deprecated(reason: "Use Medium.")', $sdl);
    }

    public function testBehavioralEnumDirectivesChangeTheBuiltEnum(): void
    {
        $result = GraphQL::executeQuery(
            $this->buildSchema(),
            '{ __type(name: "WidgetSize") { description enumValues(includeDeprecated: true) { name description isDeprecated deprecationReason } } }',
        )->toArray();
        $this->assertArrayNotHasKey('errors', $result);

        $type = $result['data']['__type'];
        $this->assertSame('Physical size of a widget.', $type['description']);
        $this->assertSame([
            ['name' => 'Small', 'description' => null, 'isDeprecated' => true, 'deprecationReason' => 'Use Medium.'],
            ['name' => 'Medium', 'description' => 'The default size.', 'isDeprecated' => false, 'deprecationReason' => null],
            ['name' => 'Large', 'description' => null, 'isDeprecated' => false, 'deprecationReason' => null],
        ], $type['enumValues']);
    }

    public function testEnumDirectivesAttachToTheirElementsAst(): void
    {
        $size = $this->buildSchema()->getType('WidgetSize');
        assert($size instanceof EnumType);

        $this->assertSame(
            ['palette' => ['name' => 'warm'], 'summarized' => ['text' => 'Physical size of a widget.']],
            self::astDirectives($size->astNode?->directives ?? []),
        );
        $this->assertSame(
            ['legacy' => [], 'deprecated' => ['reason' => 'Use Medium.']],
            self::astDirectives($size->getValue('Small')?->astNode?->directives ?? []),
        );
        $this->assertSame(
            ['annotated' => ['text' => 'The default size.']],
            self::astDirectives($size->getValue('Medium')?->astNode?->directives ?? []),
        );
        $this->assertNull($size->getValue('Large')?->astNode);
    }

    public function testEnumWithDirectivesStillResolves(): void
    {
        $result = GraphQL::executeQuery($this->buildSchema(), '{ widgetSize }')->toArray();

        $this->assertArrayNotHasKey('errors', $result);
        $this->assertSame('Medium', $result['data']['widgetSize']);
    }

    public function testEnumValueDirectivesUseTheExposedValueName(): void
    {
        $schema = $this->buildSchema();
        $speed = $schema->getType('ShippingSpeed');
        assert($speed instanceof EnumType);

        // useEnumValues: the GraphQL value is the backing value, so the astNode is named after it.
        $standard = $speed->getValue('standard')?->astNode;
        $this->assertNotNull($standard);
        $this->assertSame('standard', $standard->name->value);
        $this->assertSame(
            [['legacy', []], ['suffix', ['text' => 'fast']], ['suffix', ['text' => 'tracked']]],
            self::astDirectiveList($standard->directives),
        );

        $result = GraphQL::executeQuery($schema, '{ shippingSpeed }')->toArray();
        $this->assertArrayNotHasKey('errors', $result);
        $this->assertSame('standard', $result['data']['shippingSpeed']);
    }

    public function testBehavioralEnumValueDirectivesRunInDeclarationOrder(): void
    {
        $speed = $this->buildSchema()->getType('ShippingSpeed');
        assert($speed instanceof EnumType);

        $this->assertSame('fast tracked', $speed->getValue('standard')?->description);
    }

    public function testBareDeprecatedOnEnumCaseKeepsAnExistingReason(): void
    {
        $result = GraphQL::executeQuery(
            $this->buildSchema(),
            '{ __type(name: "ShippingSpeed") { enumValues(includeDeprecated: true) { name deprecationReason } } }',
        )->toArray();
        $this->assertArrayNotHasKey('errors', $result);

        $reasons = [];
        foreach ($result['data']['__type']['enumValues'] as $value) {
            $reasons[$value['name']] = $value['deprecationReason'];
        }

        $this->assertSame([
            'standard' => null,
            'express' => 'Use standard.',
            'freight' => 'Ships too slowly.',
            'drone' => 'No longer supported',
        ], $reasons);
    }

    public function testDirectivesOnAHiddenEnumCaseAreNotApplied(): void
    {
        $speed = $this->buildSchema()->getType('ShippingSpeed');
        assert($speed instanceof EnumType);

        $this->assertNull($speed->getValue('overnight'));

        // The hook of the directive on the hidden Sealed case throws when it runs.
        $schema = $this->buildSchema('DirectivesHookOnHiddenEnumCase');
        $schema->assertValid();

        $envelope = $schema->getType('Envelope');
        assert($envelope instanceof EnumType);

        $this->assertNotNull($envelope->getValue('Open'));
        $this->assertNull($envelope->getValue('Sealed'));
    }

    public function testRejectsMisplacedDirectiveOnAHiddenEnumCase(): void
    {
        $this->expectException(InvalidDirectiveException::class);
        $this->expectExceptionMessageMatches('/OneOf" cannot be used on ENUM_VALUE;/');

        $this->buildSchema('DirectivesOnHiddenEnumCase')->assertValid();
    }

    public function testRejectsEnumTypeDirectiveThatRenamesTheType(): void
    {
        $this->expectException(InvalidDirectiveException::class);
        $this->expectExceptionMessageMatches('/RenameDirective" renamed enum type "Color" to "Renamed"/');

        $this->buildSchema('DirectivesRenamingEnum')->assertValid();
    }

    public function testRejectsEnumValueDirectiveThatReturnsAnotherCase(): void
    {
        $this->expectException(InvalidDirectiveException::class);
        $this->expectExceptionMessageMatches('/SwapCaseDirective" returned case .*Coin::Tails from applyToEnumValue\(\) for case .*Coin::Heads\./');

        $this->buildSchema('DirectivesSwappingEnumCase')->assertValid();
    }

    /**
     * @param iterable<DirectiveNode> $directives
     *
     * @return array<string, array<string, string>> name => [arg => value]
     */
    private static function astDirectives(iterable $directives): array
    {
        $result = [];
        foreach ($directives as $directive) {
            $args = [];
            foreach ($directive->arguments as $argument) {
                $args[$argument->name->value] = $argument->value->value;
            }
            $result[$directive->name->value] = $args;
        }

        return $result;
    }

    /**
     * Like astDirectives(), but keeps every application in order, so repeated directives all show.
     *
     * @param iterable<DirectiveNode> $directives
     *
     * @return list<array{string, array<string, string>}> [name, [arg => value]]
     */
    private static function astDirectiveList(iterable $directives): array
    {
        $result = [];
        foreach ($directives as $directive) {
            $args = [];
            foreach ($directive->arguments as $argument) {
                $args[$argument->name->value] = $argument->value->value;
            }
            $result[] = [$directive->name->value, $args];
        }

        return $result;
    }
}

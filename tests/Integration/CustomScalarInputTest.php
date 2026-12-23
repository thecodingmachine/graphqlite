<?php

declare(strict_types=1);

namespace TheCodingMachine\GraphQLite\Tests\Integration;

use GraphQL\Error\DebugFlag;
use GraphQL\GraphQL;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Cache\Psr16Cache;
use TheCodingMachine\GraphQLite\Containers\BasicAutoWiringContainer;
use TheCodingMachine\GraphQLite\Containers\EmptyContainer;
use TheCodingMachine\GraphQLite\SchemaFactory;
use TheCodingMachine\GraphQLite\Tests\Fixtures\CustomScalar\Types\ColorType;
use TheCodingMachine\GraphQLite\Tests\Fixtures\CustomScalar\Types\ColorTypeMapperFactory;

/** Scalar input values reach resolvers exactly as the scalar parsed them, once. */
final class CustomScalarInputTest extends TestCase
{
    private ColorType $colorType;

    protected function setUp(): void
    {
        $this->colorType = new ColorType();
    }

    /**
     * @param array<string, mixed>|null $variables
     *
     * @return array<string, mixed>
     */
    private function execute(string $query, array|null $variables = null): array
    {
        $factory = new SchemaFactory(new Psr16Cache(new ArrayAdapter()), new BasicAutoWiringContainer(new EmptyContainer()));
        $factory->prodMode();
        $factory->addNamespace('TheCodingMachine\\GraphQLite\\Tests\\Fixtures\\CustomScalar');
        $factory->addRootTypeMapperFactory(new ColorTypeMapperFactory($this->colorType));

        return GraphQL::executeQuery($factory->createSchema(), $query, variableValues: $variables)
            ->toArray(DebugFlag::INCLUDE_DEBUG_MESSAGE);
    }

    /**
     * @param array<string, mixed>|null $variables
     *
     * @return array<string, mixed>
     */
    private function query(string $query, array|null $variables = null): array
    {
        $result = $this->execute($query, $variables);
        $this->assertSame([], $result['errors'] ?? []);

        return $result['data'];
    }

    public function testVariable(): void
    {
        $data = $this->query('query ($color: Color!) { color(color: $color) }', ['color' => '#ff0000']);

        $this->assertSame(['color' => '#ff0000'], $data);
        $this->assertSame(['#ff0000'], $this->colorType->parsedValues);
    }

    public function testLiteral(): void
    {
        $this->assertSame(['color' => '#00ff00'], $this->query('{ color(color: "#00ff00") }'));
        $this->assertSame([], $this->colorType->parsedValues);
    }

    public function testList(): void
    {
        $this->assertSame(
            ['colors' => '#ff0000,#00ff00'],
            $this->query('{ colors(colors: ["#ff0000", "#00ff00"]) }'),
        );
        $this->assertSame(
            ['colors' => '#0000ff,#ffffff'],
            $this->query('query ($colors: [Color!]!) { colors(colors: $colors) }', ['colors' => ['#0000ff', '#ffffff']]),
        );
        $this->assertSame(['#0000ff', '#ffffff'], $this->colorType->parsedValues);
    }

    public function testNullableGivenNull(): void
    {
        $this->assertSame(['optionalColor' => 'none'], $this->query('{ optionalColor(color: null) }'));
        $this->assertSame(
            ['optionalColor' => 'none'],
            $this->query('query ($color: Color) { optionalColor(color: $color) }', ['color' => null]),
        );
        $this->assertSame([], $this->colorType->parsedValues);
    }

    public function testPhpDefaultIsPassedAsDeclared(): void
    {
        $this->assertSame(['defaultColor' => '#000000'], $this->query('{ defaultColor }'));
        $this->assertSame([], $this->colorType->parsedValues);
    }

    public function testInputTypeField(): void
    {
        $this->assertSame(
            ['palette' => '#ff0000|#00ff00,#0000ff'],
            $this->query('{ palette(palette: { primary: "#ff0000", accents: ["#00ff00", "#0000ff"] }) }'),
        );
        $this->assertSame(
            ['palette' => '#111111|#222222'],
            $this->query(
                'query ($palette: PaletteInput!) { palette(palette: $palette) }',
                ['palette' => ['primary' => '#111111', 'accents' => ['#222222']]],
            ),
        );
        $this->assertEqualsCanonicalizing(['#111111', '#222222'], $this->colorType->parsedValues);
    }

    public function testDateTimeLiteral(): void
    {
        $this->assertSame(
            ['dayOf' => '2024-02-29T10:00:00+00:00'],
            $this->query('{ dayOf(date: "2024-02-29T10:00:00+00:00") }'),
        );
    }

    public function testDateTimeVariable(): void
    {
        $this->assertSame(
            ['dayOf' => '2024-02-29T10:00:00+00:00'],
            $this->query('query ($date: DateTime!) { dayOf(date: $date) }', ['date' => '2024-02-29T10:00:00+00:00']),
        );
    }

    public function testInvalidDateTimeLiteral(): void
    {
        $result = $this->execute('{ dayOf(date: "not a date") }');

        $this->assertArrayNotHasKey('data', $result);
        $this->assertSame('DateTime cannot represent "not a date"', $result['errors'][0]['message']);
        $this->assertSame([['line' => 1, 'column' => 15]], $result['errors'][0]['locations']);
    }

    public function testNonStringDateTimeLiteral(): void
    {
        $result = $this->execute('{ dayOf(date: 42) }');

        $this->assertArrayNotHasKey('data', $result);
        $this->assertSame('DateTime cannot represent a non-string value: 42', $result['errors'][0]['message']);
    }

    public function testInvalidDateTimeVariable(): void
    {
        $result = $this->execute('query ($date: DateTime!) { dayOf(date: $date) }', ['date' => 'not a date']);

        $this->assertArrayNotHasKey('data', $result);
        $this->assertSame(
            'Variable "$date" got invalid value "not a date"; DateTime cannot represent "not a date"',
            $result['errors'][0]['message'],
        );
    }

    public function testNonStringDateTimeVariable(): void
    {
        $result = $this->execute('query ($date: DateTime!) { dayOf(date: $date) }', ['date' => 42]);

        $this->assertArrayNotHasKey('data', $result);
        $this->assertSame(
            'Variable "$date" got invalid value 42; DateTime cannot represent a non-string value: 42',
            $result['errors'][0]['message'],
        );
    }
}

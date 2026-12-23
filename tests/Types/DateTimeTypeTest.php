<?php

namespace TheCodingMachine\GraphQLite\Tests\Types;

use DateTimeImmutable;
use GraphQL\Error\Error;
use GraphQL\Error\InvariantViolation;
use GraphQL\Language\AST\IntValueNode;
use GraphQL\Language\AST\StringValueNode;
use PHPUnit\Framework\TestCase;
use TheCodingMachine\GraphQLite\Types\DateTimeType;

class DateTimeTypeTest extends TestCase
{

    public function testSerialize(): void
    {
        $dateTimeType = new DateTimeType();

        $this->assertSame('2019-05-05T10:10:10+00:00', $dateTimeType->serialize(new DateTimeImmutable('2019-05-05T10:10:10+00:00')));

        $this->expectException(InvariantViolation::class);
        $dateTimeType->serialize('foo');
    }

    public function testParseLiteral(): void
    {
        $dateTimeType = new DateTimeType();

        $this->assertEquals(
            new DateTimeImmutable('2019-05-05T10:10:10+00:00'),
            $dateTimeType->parseLiteral(new StringValueNode(['value' => '2019-05-05T10:10:10+00:00'])),
        );
    }

    public function testParseLiteralRefusesInvalidDate(): void
    {
        $dateTimeType = new DateTimeType();

        $this->expectException(Error::class);
        $this->expectExceptionMessage('DateTime cannot represent "not a date"');
        $dateTimeType->parseLiteral(new StringValueNode(['value' => 'not a date']));
    }

    public function testParseLiteralRefusesNonString(): void
    {
        $dateTimeType = new DateTimeType();

        $this->expectException(Error::class);
        $this->expectExceptionMessage('DateTime cannot represent a non-string value: 42');
        $dateTimeType->parseLiteral(new IntValueNode(['value' => '42']));
    }

    public function testParseValue(): void
    {
        $dateTimeType = new DateTimeType();
        $date = new DateTimeImmutable('2019-05-05T10:10:10+00:00');

        $this->assertNull($dateTimeType->parseValue(null));
        $this->assertSame($date, $dateTimeType->parseValue($date));
        $this->assertEquals($date, $dateTimeType->parseValue('2019-05-05T10:10:10+00:00'));
    }

    public function testParseValueRefusesInvalidDate(): void
    {
        $dateTimeType = new DateTimeType();

        $this->expectException(Error::class);
        $this->expectExceptionMessage('DateTime cannot represent "not a date"');
        $dateTimeType->parseValue('not a date');
    }

    public function testParseValueRefusesNonString(): void
    {
        $dateTimeType = new DateTimeType();

        $this->expectException(Error::class);
        $this->expectExceptionMessage('DateTime cannot represent a non-string value: 42');
        $dateTimeType->parseValue(42);
    }
}

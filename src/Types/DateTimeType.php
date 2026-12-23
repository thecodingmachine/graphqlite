<?php

declare(strict_types=1);

namespace TheCodingMachine\GraphQLite\Types;

use DateTimeImmutable;
use DateTimeInterface;
use GraphQL\Error\Error;
use GraphQL\Error\InvariantViolation;
use GraphQL\Language\AST\Node;
use GraphQL\Language\AST\StringValueNode;
use GraphQL\Language\Printer;
use GraphQL\Type\Definition\ScalarType;
use GraphQL\Utils\Utils;
use Throwable;

use function is_string;

class DateTimeType extends ScalarType
{
    public string $name = 'DateTime';

    public string|null $description
        = 'The `DateTime` scalar type represents time data, represented as an ISO-8601 encoded UTC date string.';

    public function serialize(mixed $value): string
    {
        if (! $value instanceof DateTimeImmutable) {
            throw new InvariantViolation('DateTime is not an instance of DateTimeImmutable: ' . Utils::printSafe($value));
        }

        return $value->format(DateTimeInterface::ATOM);
    }

    /** @throws Error */
    public function parseValue(mixed $value): DateTimeImmutable|null
    {
        if ($value === null) {
            return null;
        }

        if ($value instanceof DateTimeImmutable) {
            return $value;
        }

        if (! is_string($value)) {
            throw new Error('DateTime cannot represent a non-string value: ' . Utils::printSafe($value));
        }

        return $this->parseString($value);
    }

    /**
     * @param array<string, mixed>|null $variables
     *
     * @throws Error
     */
    public function parseLiteral(Node $valueNode, array|null $variables = null): DateTimeImmutable
    {
        if (! $valueNode instanceof StringValueNode) {
            throw new Error('DateTime cannot represent a non-string value: ' . Printer::doPrint($valueNode), $valueNode);
        }

        return $this->parseString($valueNode->value, $valueNode);
    }

    /** @throws Error */
    private function parseString(string $value, Node|null $valueNode = null): DateTimeImmutable
    {
        try {
            return new DateTimeImmutable($value);
        } catch (Throwable) {
            throw new Error('DateTime cannot represent ' . Utils::printSafe($value), $valueNode);
        }
    }
}

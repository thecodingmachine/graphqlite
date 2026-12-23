<?php

declare(strict_types=1);

namespace TheCodingMachine\GraphQLite\Tests\Fixtures\CustomScalar\Types;

use GraphQL\Error\Error;
use GraphQL\Language\AST\Node;
use GraphQL\Language\AST\StringValueNode;
use GraphQL\Type\Definition\ScalarType;
use GraphQL\Utils\Utils;
use TheCodingMachine\GraphQLite\Tests\Fixtures\CustomScalar\Models\Color;

use function is_string;

/**
 * A hex color whose parseValue() accepts only the external form
 *
 * It records every value given to parseValue() and refuses a Color, so parsing a value twice fails.
 */
final class ColorType extends ScalarType
{
    public string $name = 'Color';

    /** @var list<mixed> */
    public array $parsedValues = [];

    public function serialize(mixed $value): string
    {
        if (! $value instanceof Color) {
            throw new Error('Color cannot serialize ' . Utils::printSafe($value));
        }

        return $value->hex;
    }

    public function parseValue(mixed $value): Color
    {
        $this->parsedValues[] = $value;

        if (! is_string($value)) {
            throw new Error('Color cannot parse ' . Utils::printSafe($value) . ', expected a hex string');
        }

        return new Color($value);
    }

    /** @param array<string, mixed>|null $variables */
    public function parseLiteral(Node $valueNode, array|null $variables = null): Color
    {
        if (! $valueNode instanceof StringValueNode) {
            throw new Error('Color expects a string literal', $valueNode);
        }

        return new Color($valueNode->value);
    }
}

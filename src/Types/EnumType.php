<?php

declare(strict_types=1);

namespace TheCodingMachine\GraphQLite\Types;

use BackedEnum;
use GraphQL\Language\AST\DirectiveNode;
use GraphQL\Type\Definition\EnumType as BaseEnumType;
use InvalidArgumentException;
use TheCodingMachine\GraphQLite\Directives\DirectiveAstBuilder;
use UnitEnum;

use function assert;
use function is_string;

/**
 * An extension of the EnumType to support native enums.
 *
 * @internal The constructor shape (an explicit list of exposed cases with resolved metadata) is a
 *     framework-internal contract with EnumTypeMapper, not a public API.
 */
class EnumType extends BaseEnumType
{
    /**
     * @param list<ExposedEnumCase> $cases The enum cases that participate in the schema, each
     *     paired with its resolved metadata.
     * @param array<string, list<DirectiveNode>> $valueDirectiveNodes Directive applications per
     *     value, keyed by the PHP case name.
     */
    public function __construct(
        array $cases,
        string $typeName,
        string|null $description,
        private readonly bool $useValues = false,
        array $valueDirectiveNodes = [],
    ) {
        $typeValues = [];
        foreach ($cases as $exposed) {
            $key = $this->serialize($exposed->case);
            $typeValues[$key] = [
                'name' => $key,
                'value' => $exposed->case,
                'description' => $exposed->description,
                'deprecationReason' => $exposed->deprecationReason,
            ];

            $directiveNodes = $valueDirectiveNodes[$exposed->case->name] ?? [];
            if ($directiveNodes === []) {
                continue;
            }

            $typeValues[$key]['astNode'] = DirectiveAstBuilder::buildEnumValueDefinitionNode($key, $directiveNodes);
        }

        parent::__construct([
            'name' => $typeName,
            'values' => $typeValues,
            'description' => $description,
        ]);
    }

    // phpcs:disable SlevomatCodingStandard.TypeHints.ParameterTypeHint.MissingNativeTypeHint

    /** @param mixed $value */
    public function serialize($value): string
    {
        if (! $value instanceof UnitEnum) {
            throw new InvalidArgumentException('Expected a UnitEnum instance');
        }

        if (! $this->useValues) {
            return $value->name;
        }

        assert($value instanceof BackedEnum);
        assert(is_string($value->value));

        return $value->value;
    }
}

<?php

declare(strict_types=1);

namespace TheCodingMachine\GraphQLite\Types;

use UnitEnum;

/**
 * A single enum case exposed in the GraphQL schema, paired with its resolved metadata. Built by
 * EnumTypeMapper, passed through any {@see \TheCodingMachine\GraphQLite\Directives\BehavioralEnumValueDirective},
 * then consumed by EnumType.
 */
final class ExposedEnumCase
{
    public function __construct(
        public readonly UnitEnum $case,
        public readonly string|null $description,
        public readonly string|null $deprecationReason,
    ) {
    }

    public function withDescription(string|null $description): self
    {
        return new self($this->case, $description, $this->deprecationReason);
    }

    public function withDeprecationReason(string|null $deprecationReason): self
    {
        return new self($this->case, $this->description, $deprecationReason);
    }
}

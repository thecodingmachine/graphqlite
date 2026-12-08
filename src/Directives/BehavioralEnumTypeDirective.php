<?php

declare(strict_types=1);

namespace TheCodingMachine\GraphQLite\Directives;

use TheCodingMachine\GraphQLite\Types\EnumType;

/**
 * An {@see EnumTypeDirective} that also runs behavior. Enums have no resolver to wrap, so this is a
 * plain transform: it gets the built enum type and returns the one to use.
 */
interface BehavioralEnumTypeDirective extends EnumTypeDirective
{
    public function applyToEnumType(EnumType $type): EnumType;
}

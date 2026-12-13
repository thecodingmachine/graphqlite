<?php

declare(strict_types=1);

namespace TheCodingMachine\GraphQLite\Directives;

/**
 * Marker for a directive on an enum type (`ENUM` location). Metadata only; implement
 * {@see BehavioralEnumTypeDirective} to change the built enum type.
 */
interface EnumTypeDirective extends TypeSystemDirective
{
}

<?php

declare(strict_types=1);

namespace TheCodingMachine\GraphQLite\Directives;

/**
 * Marker for a directive on an enum case (`ENUM_VALUE` location). Metadata only; implement
 * {@see BehavioralEnumValueDirective} to change the value's metadata.
 */
interface EnumValueDirective extends TypeSystemDirective
{
}

<?php

declare(strict_types=1);

namespace TheCodingMachine\GraphQLite\Directives;

use TheCodingMachine\GraphQLite\Types\ExposedEnumCase;

/**
 * An {@see EnumValueDirective} that also runs behavior, e.g. `@deprecated` setting the value's
 * deprecation reason. A plain transform: it gets the case's resolved metadata and returns the
 * metadata to use.
 */
interface BehavioralEnumValueDirective extends EnumValueDirective
{
    public function applyToEnumValue(ExposedEnumCase $value): ExposedEnumCase;
}

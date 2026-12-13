<?php

declare(strict_types=1);

namespace TheCodingMachine\GraphQLite\Tests\Fixtures\DirectivesHookOnHiddenEnumCase\Models;

use TheCodingMachine\GraphQLite\Annotations\EnumValue;
use TheCodingMachine\GraphQLite\Annotations\Type;
use TheCodingMachine\GraphQLite\Tests\Fixtures\DirectivesHookOnHiddenEnumCase\Directives\RefusingDirective;

/** Sealed is left out of the schema (opt-in mode), so its directive's hook must not run. */
#[Type]
enum Envelope
{
    #[EnumValue]
    case Open;

    #[RefusingDirective]
    case Sealed;
}

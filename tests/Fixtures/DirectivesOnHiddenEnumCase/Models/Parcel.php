<?php

declare(strict_types=1);

namespace TheCodingMachine\GraphQLite\Tests\Fixtures\DirectivesOnHiddenEnumCase\Models;

use TheCodingMachine\GraphQLite\Annotations\EnumValue;
use TheCodingMachine\GraphQLite\Annotations\Type;
use TheCodingMachine\GraphQLite\Directives\BuiltIn\OneOf;

/** Hidden is left out of the schema (opt-in mode), but its misplaced @oneOf must still be refused. */
#[Type]
enum Parcel
{
    #[EnumValue]
    case Visible;

    #[OneOf]
    case Hidden;
}

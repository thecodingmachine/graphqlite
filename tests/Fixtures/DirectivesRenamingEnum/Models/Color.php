<?php

declare(strict_types=1);

namespace TheCodingMachine\GraphQLite\Tests\Fixtures\DirectivesRenamingEnum\Models;

use TheCodingMachine\GraphQLite\Annotations\EnumValue;
use TheCodingMachine\GraphQLite\Annotations\Type;
use TheCodingMachine\GraphQLite\Tests\Fixtures\DirectivesRenamingEnum\Directives\RenameDirective;

#[Type]
#[RenameDirective]
enum Color
{
    #[EnumValue]
    case Red;
}

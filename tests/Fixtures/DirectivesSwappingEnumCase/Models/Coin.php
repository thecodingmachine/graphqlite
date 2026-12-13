<?php

declare(strict_types=1);

namespace TheCodingMachine\GraphQLite\Tests\Fixtures\DirectivesSwappingEnumCase\Models;

use TheCodingMachine\GraphQLite\Annotations\EnumValue;
use TheCodingMachine\GraphQLite\Annotations\Type;
use TheCodingMachine\GraphQLite\Tests\Fixtures\DirectivesSwappingEnumCase\Directives\SwapCaseDirective;

#[Type]
enum Coin
{
    #[EnumValue]
    #[SwapCaseDirective]
    case Heads;

    #[EnumValue]
    case Tails;
}

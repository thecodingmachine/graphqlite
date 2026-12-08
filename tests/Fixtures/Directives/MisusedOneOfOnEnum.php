<?php

declare(strict_types=1);

namespace TheCodingMachine\GraphQLite\Tests\Fixtures\Directives;

use TheCodingMachine\GraphQLite\Directives\BuiltIn\OneOf;

/** Misuse: `@oneOf` is an INPUT_OBJECT directive, applied here to an enum and to one of its cases. */
#[OneOf]
enum MisusedOneOfOnEnum
{
    #[OneOf]
    case Misused;
}

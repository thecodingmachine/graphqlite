<?php

declare(strict_types=1);

namespace TheCodingMachine\GraphQLite\Tests\Fixtures\DuplicateTypeNames;

use TheCodingMachine\GraphQLite\Annotations\Field;
use TheCodingMachine\GraphQLite\Annotations\Type;

/** GraphQLite generates an object type named "ShapeImpl" for it. */
#[Type]
interface Shape
{
    #[Field]
    public function name(): string;
}

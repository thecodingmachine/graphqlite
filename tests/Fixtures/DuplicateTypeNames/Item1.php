<?php

declare(strict_types=1);

namespace TheCodingMachine\GraphQLite\Tests\Fixtures\DuplicateTypeNames;

use TheCodingMachine\GraphQLite\Annotations\Field;
use TheCodingMachine\GraphQLite\Annotations\Type;

#[Type(name: 'Item')]
class Item1
{
    #[Field]
    public function name(): string
    {
        return 'item1';
    }
}

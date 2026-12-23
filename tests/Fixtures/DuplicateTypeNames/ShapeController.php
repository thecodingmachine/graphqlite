<?php

declare(strict_types=1);

namespace TheCodingMachine\GraphQLite\Tests\Fixtures\DuplicateTypeNames;

use TheCodingMachine\GraphQLite\Annotations\Query;

class ShapeController
{
    #[Query]
    public function shape(): ShapeImpl
    {
        return new ShapeImpl();
    }
}

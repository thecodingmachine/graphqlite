<?php

declare(strict_types=1);

namespace TheCodingMachine\GraphQLite\Tests\Fixtures\ExtendUnmappedParentClass\Types;

use TheCodingMachine\GraphQLite\Annotations\ExtendType;
use TheCodingMachine\GraphQLite\Annotations\Field;
use TheCodingMachine\GraphQLite\Tests\Fixtures\ExtendUnmappedParentClass\Models\Car;

/** Its description makes GraphQLite throw when the type is extended twice. */
#[ExtendType(name: 'Car', description: 'A car')]
class CarExtension
{
    #[Field]
    public function wheels(Car $car): int
    {
        return 4;
    }
}

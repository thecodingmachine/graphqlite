<?php

declare(strict_types=1);

namespace TheCodingMachine\GraphQLite\Tests\Fixtures\ExtendUnmappedParentClass\Types;

use TheCodingMachine\GraphQLite\Annotations\ExtendType;
use TheCodingMachine\GraphQLite\Annotations\Field;
use TheCodingMachine\GraphQLite\Tests\Fixtures\ExtendUnmappedParentClass\Models\MotorVehicle;

#[ExtendType(class: MotorVehicle::class)]
class MotorVehicleExtension
{
    #[Field]
    public function horsepower(MotorVehicle $motorVehicle): int
    {
        return 90;
    }
}

<?php

declare(strict_types=1);

namespace TheCodingMachine\GraphQLite\Tests\Fixtures\ExtendUnmappedParentClass\Controllers;

use TheCodingMachine\GraphQLite\Annotations\Query;
use TheCodingMachine\GraphQLite\Tests\Fixtures\ExtendUnmappedParentClass\Models\Car;
use TheCodingMachine\GraphQLite\Tests\Fixtures\ExtendUnmappedParentClass\Models\Vehicle;

class VehicleController
{
    /** The only root field, so that Car is reached by its name alone. */
    #[Query]
    public function vehicle(): Vehicle
    {
        return new Car();
    }
}

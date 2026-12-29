<?php

declare(strict_types=1);

namespace TheCodingMachine\GraphQLite\Tests\Fixtures\NestedInput\Controllers;

use TheCodingMachine\GraphQLite\Annotations\Query;
use TheCodingMachine\GraphQLite\Tests\Fixtures\NestedInput\Models\Parcel;

final class ParcelController
{
    #[Query]
    public function route(Parcel $parcel): string
    {
        return $parcel->sender->city . ' to ' . $parcel->recipient->city;
    }
}

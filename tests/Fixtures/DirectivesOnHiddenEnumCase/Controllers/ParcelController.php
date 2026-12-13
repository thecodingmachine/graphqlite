<?php

declare(strict_types=1);

namespace TheCodingMachine\GraphQLite\Tests\Fixtures\DirectivesOnHiddenEnumCase\Controllers;

use TheCodingMachine\GraphQLite\Annotations\Query;
use TheCodingMachine\GraphQLite\Tests\Fixtures\DirectivesOnHiddenEnumCase\Models\Parcel;

final class ParcelController
{
    #[Query]
    public function parcel(): Parcel
    {
        return Parcel::Visible;
    }
}

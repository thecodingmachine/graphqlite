<?php

declare(strict_types=1);

namespace TheCodingMachine\GraphQLite\Tests\Fixtures\ExtendUnmappedParentClass\Types;

use TheCodingMachine\GraphQLite\Annotations\Field;
use TheCodingMachine\GraphQLite\Annotations\Type;
use TheCodingMachine\GraphQLite\Tests\Fixtures\ExtendUnmappedParentClass\Models\Trailer;

#[Type(class: Trailer::class, name: 'TrailerSummary', default: false)]
class TrailerSummaryType
{
    #[Field]
    public function plate(Trailer $trailer): string
    {
        return $trailer->plate;
    }
}

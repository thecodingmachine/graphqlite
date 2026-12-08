<?php

declare(strict_types=1);

namespace TheCodingMachine\GraphQLite\Tests\Fixtures\DirectivesSwappingEnumCase\Controllers;

use TheCodingMachine\GraphQLite\Annotations\Query;
use TheCodingMachine\GraphQLite\Tests\Fixtures\DirectivesSwappingEnumCase\Models\Coin;

final class CoinController
{
    #[Query]
    public function coin(): Coin
    {
        return Coin::Heads;
    }
}

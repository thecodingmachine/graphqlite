<?php

declare(strict_types=1);

namespace TheCodingMachine\GraphQLite\Tests\Fixtures\LazyRootFields;

use TheCodingMachine\GraphQLite\Annotations\HideIfUnauthorized;
use TheCodingMachine\GraphQLite\Annotations\Logged;
use TheCodingMachine\GraphQLite\Annotations\Mutation;
use TheCodingMachine\GraphQLite\Annotations\Query;

class HiddenController
{
    #[Query]
    #[Logged]
    #[HideIfUnauthorized]
    public function secret(): string
    {
        return 'secret';
    }

    #[Mutation]
    #[Logged]
    #[HideIfUnauthorized]
    public function doSecret(): string
    {
        return 'doSecret';
    }
}

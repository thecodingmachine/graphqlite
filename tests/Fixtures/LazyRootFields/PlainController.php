<?php

declare(strict_types=1);

namespace TheCodingMachine\GraphQLite\Tests\Fixtures\LazyRootFields;

use TheCodingMachine\GraphQLite\Annotations\Mutation;
use TheCodingMachine\GraphQLite\Annotations\Query;
use TheCodingMachine\GraphQLite\Annotations\Subscription;

class PlainController
{
    #[Query]
    public function plain(): string
    {
        return 'plain';
    }

    #[Query(name: 'named')]
    public function anotherQuery(): string
    {
        return 'named';
    }

    #[Mutation]
    public function doPlain(): string
    {
        return 'doPlain';
    }

    #[Subscription(outputType: 'String')]
    public function onPlain(): void
    {
    }
}

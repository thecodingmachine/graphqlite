<?php

declare(strict_types=1);

namespace TheCodingMachine\GraphQLite\Tests\Fixtures\LazyRootFields;

use TheCodingMachine\GraphQLite\Annotations\Mutation;
use TheCodingMachine\GraphQLite\Annotations\Query;
use TheCodingMachine\GraphQLite\Annotations\Subscription;

class OtherController
{
    #[Query]
    public function other(): string
    {
        return 'other';
    }

    #[Mutation]
    public function doOther(): string
    {
        return 'doOther';
    }

    #[Subscription(outputType: 'String')]
    public function onOther(): void
    {
    }
}

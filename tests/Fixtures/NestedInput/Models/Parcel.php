<?php

declare(strict_types=1);

namespace TheCodingMachine\GraphQLite\Tests\Fixtures\NestedInput\Models;

use TheCodingMachine\GraphQLite\Annotations\Field;
use TheCodingMachine\GraphQLite\Annotations\Input;

#[Input]
final class Parcel
{
    #[Field]
    public Address $sender;

    public function __construct(
        #[Field]
        public readonly Address $recipient,
    ) {
    }
}

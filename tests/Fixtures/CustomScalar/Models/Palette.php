<?php

declare(strict_types=1);

namespace TheCodingMachine\GraphQLite\Tests\Fixtures\CustomScalar\Models;

use TheCodingMachine\GraphQLite\Annotations\Field;
use TheCodingMachine\GraphQLite\Annotations\Input;

#[Input]
final class Palette
{
    /** @var Color[] */
    #[Field]
    public array $accents = [];

    public function __construct(
        #[Field]
        public readonly Color $primary,
    ) {
    }
}

<?php

declare(strict_types=1);

namespace TheCodingMachine\GraphQLite\Tests\Fixtures\CustomScalar\Models;

/** Internal value of the Color scalar */
final class Color
{
    public function __construct(public readonly string $hex)
    {
    }
}

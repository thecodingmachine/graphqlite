<?php

declare(strict_types=1);

namespace TheCodingMachine\GraphQLite\Tests\Fixtures\ExtendHandBuiltType\Models;

/** Mapped by a hand-built ObjectType registered with StaticTypeMapper. */
final class Gadget
{
    public function __construct(public readonly string $label)
    {
    }
}

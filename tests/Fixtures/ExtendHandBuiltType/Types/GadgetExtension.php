<?php

declare(strict_types=1);

namespace TheCodingMachine\GraphQLite\Tests\Fixtures\ExtendHandBuiltType\Types;

use TheCodingMachine\GraphQLite\Annotations\ExtendType;
use TheCodingMachine\GraphQLite\Annotations\Field;
use TheCodingMachine\GraphQLite\Tests\Fixtures\ExtendHandBuiltType\Models\Gadget;

use function str_repeat;
use function strtoupper;

#[ExtendType(class: Gadget::class)]
final class GadgetExtension
{
    #[Field]
    public function shout(Gadget $gadget): string
    {
        return strtoupper($gadget->label);
    }

    #[Field]
    public function repeat(Gadget $gadget, int $times): string
    {
        return str_repeat($gadget->label, $times);
    }
}

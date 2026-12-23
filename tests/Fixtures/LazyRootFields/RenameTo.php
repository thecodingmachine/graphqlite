<?php

declare(strict_types=1);

namespace TheCodingMachine\GraphQLite\Tests\Fixtures\LazyRootFields;

use Attribute;
use TheCodingMachine\GraphQLite\Annotations\MiddlewareAnnotationInterface;

#[Attribute(Attribute::TARGET_METHOD)]
class RenameTo implements MiddlewareAnnotationInterface
{
    public function __construct(public readonly string $name)
    {
    }
}

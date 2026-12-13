<?php

declare(strict_types=1);

namespace TheCodingMachine\GraphQLite\Tests\Fixtures\DirectivesIntegration\Directives;

use Attribute;
use TheCodingMachine\GraphQLite\Directives\BehavioralEnumTypeDirective;
use TheCodingMachine\GraphQLite\Directives\DirectiveDefinition;
use TheCodingMachine\GraphQLite\Directives\DirectiveLocation;
use TheCodingMachine\GraphQLite\Types\EnumType;

#[Attribute(Attribute::TARGET_CLASS)]
final class SummarizedDirective implements BehavioralEnumTypeDirective
{
    public function __construct(public readonly string $text)
    {
    }

    public static function definition(): DirectiveDefinition
    {
        return new DirectiveDefinition(
            name: 'summarized',
            locations: [DirectiveLocation::ENUM],
        );
    }

    public function applyToEnumType(EnumType $type): EnumType
    {
        $type->description = $this->text;

        return $type;
    }
}

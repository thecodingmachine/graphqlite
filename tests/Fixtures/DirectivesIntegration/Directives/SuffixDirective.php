<?php

declare(strict_types=1);

namespace TheCodingMachine\GraphQLite\Tests\Fixtures\DirectivesIntegration\Directives;

use Attribute;
use TheCodingMachine\GraphQLite\Directives\BehavioralEnumValueDirective;
use TheCodingMachine\GraphQLite\Directives\DirectiveDefinition;
use TheCodingMachine\GraphQLite\Directives\DirectiveLocation;
use TheCodingMachine\GraphQLite\Types\ExposedEnumCase;

use function trim;

/** Repeatable; appends to the value's description, so the result shows the order directives ran in. */
#[Attribute(Attribute::TARGET_CLASS_CONSTANT | Attribute::IS_REPEATABLE)]
final class SuffixDirective implements BehavioralEnumValueDirective
{
    public function __construct(public readonly string $text)
    {
    }

    public static function definition(): DirectiveDefinition
    {
        return new DirectiveDefinition(
            name: 'suffix',
            locations: [DirectiveLocation::ENUM_VALUE],
        );
    }

    public function applyToEnumValue(ExposedEnumCase $value): ExposedEnumCase
    {
        return $value->withDescription(trim(($value->description ?? '') . ' ' . $this->text));
    }
}

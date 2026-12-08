<?php

declare(strict_types=1);

namespace TheCodingMachine\GraphQLite\Tests\Fixtures\DirectivesIntegration\Models;

use TheCodingMachine\GraphQLite\Annotations\EnumValue;
use TheCodingMachine\GraphQLite\Annotations\Type;
use TheCodingMachine\GraphQLite\Directives\BuiltIn\Deprecated;
use TheCodingMachine\GraphQLite\Tests\Fixtures\DirectivesIntegration\Directives\LegacyDirective;
use TheCodingMachine\GraphQLite\Tests\Fixtures\DirectivesIntegration\Directives\SuffixDirective;

/** Exposed by backing value, in opt-in mode: Overnight has no #[EnumValue], so it's hidden. */
#[Type(useEnumValues: true)]
enum ShippingSpeed: string
{
    #[EnumValue]
    #[LegacyDirective]
    #[SuffixDirective(text: 'fast')]
    #[SuffixDirective(text: 'tracked')]
    case Standard = 'standard';

    #[EnumValue(deprecationReason: 'Use standard.')]
    #[Deprecated]
    case Express = 'express';

    /** @deprecated Ships too slowly. */
    #[EnumValue]
    #[Deprecated]
    case Freight = 'freight';

    #[EnumValue]
    #[Deprecated]
    case Drone = 'drone';

    #[LegacyDirective]
    case Overnight = 'overnight';
}

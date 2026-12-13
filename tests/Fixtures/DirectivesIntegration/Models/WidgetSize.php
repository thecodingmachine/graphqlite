<?php

declare(strict_types=1);

namespace TheCodingMachine\GraphQLite\Tests\Fixtures\DirectivesIntegration\Models;

use TheCodingMachine\GraphQLite\Annotations\EnumValue;
use TheCodingMachine\GraphQLite\Annotations\Type;
use TheCodingMachine\GraphQLite\Directives\BuiltIn\Deprecated;
use TheCodingMachine\GraphQLite\Tests\Fixtures\DirectivesIntegration\Directives\AnnotatedDirective;
use TheCodingMachine\GraphQLite\Tests\Fixtures\DirectivesIntegration\Directives\LegacyDirective;
use TheCodingMachine\GraphQLite\Tests\Fixtures\DirectivesIntegration\Directives\PaletteDirective;
use TheCodingMachine\GraphQLite\Tests\Fixtures\DirectivesIntegration\Directives\SummarizedDirective;

#[Type]
#[PaletteDirective(name: 'warm')]
#[SummarizedDirective(text: 'Physical size of a widget.')]
enum WidgetSize
{
    #[EnumValue]
    #[LegacyDirective]
    #[Deprecated(reason: 'Use Medium.')]
    case Small;

    #[EnumValue]
    #[AnnotatedDirective(text: 'The default size.')]
    case Medium;

    #[EnumValue]
    case Large;
}

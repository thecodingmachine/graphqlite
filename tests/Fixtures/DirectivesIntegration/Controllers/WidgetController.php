<?php

declare(strict_types=1);

namespace TheCodingMachine\GraphQLite\Tests\Fixtures\DirectivesIntegration\Controllers;

use TheCodingMachine\GraphQLite\Annotations\Query;
use TheCodingMachine\GraphQLite\Tests\Fixtures\DirectivesIntegration\Directives\UppercaseDirective;
use TheCodingMachine\GraphQLite\Tests\Fixtures\DirectivesIntegration\Inputs\OneOfLookup;
use TheCodingMachine\GraphQLite\Tests\Fixtures\DirectivesIntegration\Inputs\WidgetLookup;
use TheCodingMachine\GraphQLite\Tests\Fixtures\DirectivesIntegration\Models\ShippingSpeed;
use TheCodingMachine\GraphQLite\Tests\Fixtures\DirectivesIntegration\Models\Widget;
use TheCodingMachine\GraphQLite\Tests\Fixtures\DirectivesIntegration\Models\WidgetSize;

final class WidgetController
{
    #[Query]
    #[UppercaseDirective]
    public function tagline(): string
    {
        return 'hello world';
    }

    #[Query]
    public function findWidget(WidgetLookup $lookup): Widget
    {
        return new Widget($lookup->sku ?? 'id-' . ($lookup->id ?? 0));
    }

    #[Query]
    public function findOneOf(OneOfLookup $lookup): Widget
    {
        return new Widget($lookup->sku ?? 'id-' . ($lookup->id ?? 0));
    }

    #[Query]
    public function widgetSize(): WidgetSize
    {
        return WidgetSize::Medium;
    }

    #[Query]
    public function shippingSpeed(): ShippingSpeed
    {
        return ShippingSpeed::Standard;
    }
}

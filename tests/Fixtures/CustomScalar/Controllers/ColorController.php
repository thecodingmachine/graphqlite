<?php

declare(strict_types=1);

namespace TheCodingMachine\GraphQLite\Tests\Fixtures\CustomScalar\Controllers;

use DateTimeImmutable;
use DateTimeInterface;
use TheCodingMachine\GraphQLite\Annotations\Query;
use TheCodingMachine\GraphQLite\Tests\Fixtures\CustomScalar\Models\Color;
use TheCodingMachine\GraphQLite\Tests\Fixtures\CustomScalar\Models\Palette;

use function array_map;
use function implode;

final class ColorController
{
    #[Query]
    public function color(Color $color): string
    {
        return $color->hex;
    }

    /** @param Color[] $colors */
    #[Query]
    public function colors(array $colors): string
    {
        return implode(',', array_map(static fn (Color $color): string => $color->hex, $colors));
    }

    #[Query]
    public function optionalColor(Color|null $color): string
    {
        return $color?->hex ?? 'none';
    }

    #[Query]
    public function defaultColor(Color $color = new Color('#000000')): string
    {
        return $color->hex;
    }

    #[Query]
    public function palette(Palette $palette): string
    {
        return $palette->primary->hex . '|' . implode(',', array_map(static fn (Color $color): string => $color->hex, $palette->accents));
    }

    #[Query]
    public function dayOf(DateTimeImmutable $date): string
    {
        return $date->format(DateTimeInterface::ATOM);
    }
}

<?php

declare(strict_types=1);

namespace TheCodingMachine\GraphQLite\Tests\Fixtures\DirectivesRenamingEnum\Controllers;

use TheCodingMachine\GraphQLite\Annotations\Query;
use TheCodingMachine\GraphQLite\Tests\Fixtures\DirectivesRenamingEnum\Models\Color;

final class ColorController
{
    #[Query]
    public function color(): Color
    {
        return Color::Red;
    }
}

<?php

declare(strict_types=1);

namespace TheCodingMachine\GraphQLite\Tests\Fixtures\Integration\Controllers;

use TheCodingMachine\GraphQLite\Annotations\Query;

class DefaultArgumentsController
{
    #[Query]
    public function pageWithDefaults(int $limit = 25, int|null $page = 1): string
    {
        return 'limit: ' . $limit . ', page: ' . ($page ?? 'null');
    }
}

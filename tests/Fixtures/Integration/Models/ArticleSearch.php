<?php

declare(strict_types=1);

namespace TheCodingMachine\GraphQLite\Tests\Fixtures\Integration\Models;

use TheCodingMachine\GraphQLite\Annotations\Factory;

/** A factory input whose parameters have defaults: non-nullable `$limit`, nullable `$term`. */
class ArticleSearch
{
    public function __construct(
        public readonly int $limit,
        public readonly string|null $term,
    ) {
    }

    #[Factory]
    public static function create(int $limit = 25, string|null $term = 'any'): self
    {
        return new self($limit, $term);
    }
}

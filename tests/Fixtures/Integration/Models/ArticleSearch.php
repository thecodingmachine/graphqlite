<?php

declare(strict_types=1);

namespace TheCodingMachine\GraphQLite\Tests\Fixtures\Integration\Models;

use TheCodingMachine\GraphQLite\Annotations\Factory;

/** A factory input whose parameters all have defaults: non-nullable `$limit` and `$tags`, nullable `$term`. */
class ArticleSearch
{
    /** @param string[] $tags */
    public function __construct(
        public readonly int $limit,
        public readonly string|null $term,
        public readonly array $tags,
    ) {
    }

    /** @param string[] $tags */
    #[Factory]
    public static function create(int $limit = 25, string|null $term = 'any', array $tags = []): self
    {
        return new self($limit, $term, $tags);
    }
}

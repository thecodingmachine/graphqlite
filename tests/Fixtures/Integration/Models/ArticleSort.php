<?php

declare(strict_types=1);

namespace TheCodingMachine\GraphQLite\Tests\Fixtures\Integration\Models;

use TheCodingMachine\GraphQLite\Annotations\Field;
use TheCodingMachine\GraphQLite\Annotations\Input;

/** An input whose setters have defaults that differ from the properties', to show a setter isn't called on omission. */
#[Input]
class ArticleSort
{
    #[Field]
    public int $limit = 10;

    private string $direction = 'ASC';

    /** @var string[] */
    private array $fields = ['title'];

    #[Field]
    public function setDirection(string $direction = 'DESC'): void
    {
        $this->direction = $direction;
    }

    /** @param string[] $fields */
    #[Field]
    public function setFields(array $fields = []): void
    {
        $this->fields = $fields;
    }

    public function getDirection(): string
    {
        return $this->direction;
    }

    /** @return string[] */
    public function getFields(): array
    {
        return $this->fields;
    }
}

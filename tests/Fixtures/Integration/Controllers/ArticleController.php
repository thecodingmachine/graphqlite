<?php

declare(strict_types=1);

namespace TheCodingMachine\GraphQLite\Tests\Fixtures\Integration\Controllers;

use TheCodingMachine\GraphQLite\Annotations\Cost;
use TheCodingMachine\GraphQLite\Annotations\Mutation;
use TheCodingMachine\GraphQLite\Annotations\Query;
use TheCodingMachine\GraphQLite\Tests\Fixtures\Integration\Models\Article;
use TheCodingMachine\GraphQLite\Tests\Fixtures\Integration\Models\ArticleSearch;
use TheCodingMachine\GraphQLite\Tests\Fixtures\Integration\Models\ArticleSort;
use TheCodingMachine\GraphQLite\Tests\Fixtures\Integration\Models\UpdateArticleInput;
use TheCodingMachine\GraphQLite\Undefined;

use function implode;
use function var_export;

class ArticleController
{
    /** @return Article[] */
    #[Query]
    #[Cost(complexity: 5, multipliers: ['take'], defaultMultiplier: 500)]
    public function articles(int|null $take = 10): array
    {
        return [
            new Article('Title'),
        ];
    }

    #[Query]
    public function articlesPage(int $limit = 25, int|null $offset = 0): string
    {
        return 'limit: ' . $limit . ', offset: ' . var_export($offset, true);
    }

    #[Query]
    public function searchArticles(ArticleSearch $search): string
    {
        return 'limit: ' . $search->limit . ', term: ' . var_export($search->term, true);
    }

    #[Query]
    public function sortArticles(ArticleSort $sort): string
    {
        return $sort->getDirection() . ' by ' . implode(', ', $sort->getFields());
    }

    #[Mutation]
    public function createArticle(Article $article): Article
    {
        return $article;
    }

    #[Mutation]
    public function updateArticle(UpdateArticleInput $input): Article
    {
        $article = new Article('test');
        $article->magazine = 'The New Yorker';
        $article->tags = ['tech', 'news'];

        $article->summary = $input->summary;

        if ($input->magazine !== Undefined::VALUE) {
            $article->magazine = $input->magazine;
        }

        if ($input->tags !== Undefined::VALUE) {
            $article->tags = $input->tags;
        }

        return $article;
    }
}

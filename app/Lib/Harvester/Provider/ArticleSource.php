<?php
namespace App\Lib\Harvester\Provider;

/**
 * Article extraction (Ujeebu /extract): an article page's own text with its title, author and
 * publication date, for a row whose own page is an article (the tool policy's match: an
 * article-shaped kind of row). Null when the page is not an article.
 */
interface ArticleSource
{
    /** @return ?array{title: string, text: string, author: string, published: string, site: string, is_article: ?float} */
    public function article(string $url): ?array;
}

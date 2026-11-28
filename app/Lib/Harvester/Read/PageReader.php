<?php
namespace App\Lib\Harvester\Read;

/**
 * Reads one page into rows for a dataset schema. The implementation picks the path per URL:
 * structured data already on a fetched page, else a site recipe, else page markdown + LLM.
 */
interface PageReader
{
    /**
     * @param list<\App\Lib\Harvester\Field>|list<string> $schema the dataset's fields
     * @param string $mode 'listing' (many entries) or 'record' (the page is one entry)
     * @param array<string,mixed> $hints optional: html (page already fetched), js (render JS),
     *        recipe_only (no markdown/LLM path), recipe (the recipe name to read with, e.g. a site
     *        search's result recipe), settings (extra request settings for every call, e.g. auto_proxy),
     *        page_html (the page as another fetch left it, e.g. a page reveal: read as it is, never fetched)
     * @return array{entries: list<array<string,mixed>>, page_type: ?string, via: string, credits: int,
     *         next_url: ?string, title?: ?string, html?: ?string, errors?: list<array{stage:string,error:string}>,
     *         fetched?: bool}
     *         `via` is recipe | markdown-llm | html-llm | learned-recipe (a layout's learned recipe, no LLM call) | structured | none. `errors` lists paths that failed
     *         before one answered. `fetched` is false when the read used only saved copies of the page
     *         (absent: it counts as fetched). Throws when every path failed.
     */
    public function read(string $url, array $schema, string $mode, array $hints = []): array;
}

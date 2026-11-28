<?php
namespace App\Lib\Harvester\Provider;

use App\Lib\Harvester\Read\PageSource;

final class FallbackPageSource implements PageSource
{
    /** @param list<PageSource> $chain */
    public function __construct(private readonly array $chain) {}

    public function markdown(string $url, array $opts = []): string
    {
        return $this->first(static fn(PageSource $p) => $p->markdown($url, $opts));
    }

    public function scrapeRecipe(string $url, string $recipe, array $settings = []): array
    {
        return $this->first(static fn(PageSource $p) => $p->scrapeRecipe($url, $recipe, $settings));
    }

    /** The first page source of the chain that extracts articles, or null. */
    public function articles(): ?ArticleSource
    {
        foreach ($this->chain as $p) {
            if ($p instanceof ArticleSource) { return $p; }
        }
        return null;
    }

    /** The first page source of the chain that takes a script (a page reveal's scrape), or null. */
    public function scripted(): ?ScriptedScrape
    {
        foreach ($this->chain as $p) {
            if ($p instanceof ScriptedScrape) {
                return $p;
            }
        }
        return null;
    }

    private function first(callable $call): mixed
    {
        $last = null;
        foreach ($this->chain as $p) {
            try { return $call($p); }
            catch (\Throwable $e) { $last = $e; }
        }
        throw $last ?? new \RuntimeException('no page providers configured');
    }
}

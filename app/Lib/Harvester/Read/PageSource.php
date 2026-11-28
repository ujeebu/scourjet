<?php
namespace App\Lib\Harvester\Read;

/** The page endpoints a reader needs from a provider: markdown for the LLM, and named recipes. */
interface PageSource
{
    /** @param array<string,mixed> $opts */
    public function markdown(string $url, array $opts = []): string;

    /**
     * @param array<string,mixed> $settings
     * @return array<mixed> the JSON body
     */
    public function scrapeRecipe(string $url, string $recipe, array $settings = []): array;
}

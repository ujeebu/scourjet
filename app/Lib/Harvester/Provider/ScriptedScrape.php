<?php
namespace App\Lib\Harvester\Provider;

/**
 * A rendered scrape whose parameters go in a JSON body (a script, page actions): what a page
 * reveal fetches through. The answer's body as it came (the page HTML, or the JSON wrapper when
 * asked for), and the credits it cost.
 */
interface ScriptedScrape
{
    /**
     * @param array<string,mixed> $params the scrape parameters but the url (custom_js, wait_for, actions...)
     * @return array{body: string, credits: int}
     */
    public function scrapeScripted(string $url, array $params): array;

    /** True when the scrape API takes every one of $params (its synced description lists them). @param list<string> $params */
    public function accepts(array $params): bool;
}

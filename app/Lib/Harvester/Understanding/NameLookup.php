<?php
namespace App\Lib\Harvester\Understanding;

/**
 * Looks a named thing up before a search is drafted, once the person has answered the reading's
 * questions and only when the answers left the name unclear (Understander): one web search for the
 * name and, when its top result is clearly the name's own site, one read of that page. What it found
 * is evidence for the reading (AssignmentReader), never a row.
 */
interface NameLookup
{
    /**
     * @param array{location?:string, lang?:string} $opts the search's place and language, when it has them
     * @return array{name:string, results:list<array{title:string, url:string, description:string}>, own_site:?string, page:string, credits:float, reads:int}
     *         what the web said about the name: its top results, the own site read (its url and an excerpt), the credits spent and pages read
     */
    public function lookup(string $name, array $opts = []): array;
}

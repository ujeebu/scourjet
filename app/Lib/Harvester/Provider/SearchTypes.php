<?php
namespace App\Lib\Harvester\Provider;

/**
 * A search provider that says which search types it serves (search, news, maps, jobs, videos: Settings\Adapters, the
 * capability matrix): a chain never sends it a type it lacks (FallbackSerpProvider), and the planner is never offered one no
 * provider of the install serves (Engine\Plan\Arsenal).
 */
interface SearchTypes
{
    /** @return list<string> */
    public function searchTypes(): array;
}

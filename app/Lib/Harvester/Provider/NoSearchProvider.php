<?php
namespace App\Lib\Harvester\Provider;

/**
 * The search of an install with no search provider (self-hosted, no Ujeebu or Serper key: Settings\ProviderSetup::NO_SEARCH):
 * every search finds nothing, so a pass reads only the pages its plan names. Its planner is offered no search tool
 * (Engine\Plan\Arsenal), so a search reaches it only from the engine's own follow-up queries.
 */
final class NoSearchProvider implements SerpProvider
{
    public function search(string $query, array $opts = []): array
    {
        return [];
    }
}

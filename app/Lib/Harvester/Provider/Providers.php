<?php
namespace App\Lib\Harvester\Provider;

use App\Lib\Harvester\Read\PageSource;

final class Providers
{
    /** @param ?PageSource $pages recipe + markdown endpoints of the scrape chain (null when no instance offers them) */
    public function __construct(
        public readonly SerpProvider $serp,
        public readonly ScrapeProvider $scrape,
        public readonly ?PageSource $pages = null,
    ) {}
}

<?php
namespace App\Lib\Harvester\Discovery;

final readonly class DiscoveryInput
{
    /**
     * @param string $kind   'query' or 'url'
     * @param string $value  The query string or URL
     * @param array  $params Optional per-input parameters (e.g. search_type)
     */
    public function __construct(
        public string $kind,
        public string $value,
        public array $params = [],
    ) {}
}

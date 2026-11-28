<?php
namespace App\Lib\Harvester\Provider;

interface ScrapeProvider
{
    /** @param array<string,scalar> $opts e.g. ['js'=>0] @return string raw page body */
    public function fetch(string $url, array $opts = []): string;
}

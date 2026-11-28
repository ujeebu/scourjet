<?php
namespace App\Lib\Harvester\Provider;

interface SerpProvider
{
    /**
     * @param array<string,scalar> $opts e.g. ['location'=>'ma','lang'=>'fr']
     * @return list<array{title:?string,link:?string,description:?string,position:?int}>
     */
    public function search(string $query, array $opts = []): array;
}

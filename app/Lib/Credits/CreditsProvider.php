<?php

namespace App\Lib\Credits;

/**
 * Fetches a data provider's credit balance. Pluggable per provider; only Ujeebu
 * is wired today (see UjeebuCreditsProvider).
 */
interface CreditsProvider
{
    /**
     * @return array{plan:?string,used:int,quota:int,remaining:int}
     * @throws \RuntimeException on network / auth / parse failure
     */
    public function fetch(string $apiKey): array;
}

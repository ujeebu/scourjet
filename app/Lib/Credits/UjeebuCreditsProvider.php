<?php

namespace App\Lib\Credits;

use App\Lib\Harvester\Http\HttpTransport;

/**
 * Ujeebu credit balance via GET {baseUrl}/account with an `ApiKey` header
 * (the same auth the harvester's UjeebuProvider uses). Response carries
 * `plan`, `used`, `quota`, `used_percent`; remaining = quota - used. Ujeebu
 * limits this to 10 calls/min, so callers (CreditsService) must cache.
 */
final class UjeebuCreditsProvider implements CreditsProvider
{
    public function __construct(
        private readonly HttpTransport $http,
        private readonly string $baseUrl = 'https://api.ujeebu.com'
    ) {}

    public function fetch(string $apiKey): array
    {
        $resp = $this->http->get(rtrim($this->baseUrl, '/') . '/account', ['ApiKey' => $apiKey]);
        if (!$resp->ok()) {
            throw new \RuntimeException('Ujeebu /account returned a non-2xx response.');
        }
        $j = $resp->json() ?? [];
        $used  = (int) ($j['used'] ?? 0);
        $quota = (int) ($j['quota'] ?? 0);
        return [
            'plan'      => isset($j['plan']) ? (string) $j['plan'] : null,
            'used'      => $used,
            'quota'     => $quota,
            'remaining' => max(0, $quota - $used),
        ];
    }
}

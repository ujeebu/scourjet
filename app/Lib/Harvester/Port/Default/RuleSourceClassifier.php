<?php
namespace App\Lib\Harvester\Port\Default;

use App\Lib\Harvester\Port\SourceClassifier;

final class RuleSourceClassifier implements SourceClassifier
{
    public function classify(string $url, array $signals = []): array
    {
        // Check if host is in social/aggregator blocklist first (highest priority)
        $host = strtolower((string) (parse_url($url, PHP_URL_HOST) ?: ''));
        if ($this->isBlocklisted($host)) {
            return [
                'label' => 'social',
                'trustWeight' => 0.1,
            ];
        }

        // Check if isDirectory signal is set
        if (($signals['isDirectory'] ?? false) === true) {
            return [
                'label' => 'directory',
                'trustWeight' => 0.7,
            ];
        }

        // Default: practice site
        return [
            'label' => 'practice-site',
            'trustWeight' => 0.5,
        ];
    }

    /**
     * Check if a host is in the social/aggregator blocklist.
     * Handles both exact matches and subdomain matches.
     */
    private function isBlocklisted(string $host): bool
    {
        return $host !== '' && \App\Lib\Harvester\NonSourceHosts::contains($host);
    }
}

<?php
namespace App\Lib\Harvester\Port;

interface SourceClassifier
{
    /**
     * Classify a URL as a source type and assign a trust weight.
     *
     * @param string $url the URL to classify
     * @param array<string,mixed> $signals optional context signals (e.g., isDirectory)
     *
     * @return array{label:string, trustWeight:float}
     *   - label: classification (e.g., 'social', 'directory', 'practice-site')
     *   - trustWeight: float between 0 and 1 indicating data quality confidence
     */
    public function classify(string $url, array $signals = []): array;
}

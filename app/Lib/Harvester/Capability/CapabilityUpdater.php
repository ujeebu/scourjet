<?php
namespace App\Lib\Harvester\Capability;

use App\Lib\Harvester\Http\HttpTransport;

/**
 * Fetches provider API specs (OpenAPI/Swagger) and writes/refreshes
 * capability JSON files in the capabilities config directory.
 *
 * Notes already present in an existing file are preserved across updates.
 */
final class CapabilityUpdater
{
    public function __construct(private readonly HttpTransport $http) {}

    /**
     * Fetch and update capability JSON files for each provider.
     *
     * @param  array<string, string> $sources  provider-type => spec URL
     * @param  string                $outDir   directory to write <type>.json files into
     * @return array<string, array{status: string, endpoints?: list<string>, error?: string}>
     */
    public function update(array $sources, string $outDir): array
    {
        $summary = [];

        foreach ($sources as $type => $url) {
            try {
                $response = $this->http->get($url);
            } catch (\Throwable $e) {
                $summary[$type] = ['status' => 'error', 'error' => $e->getMessage()];
                continue;
            }

            if (!$response->ok()) {
                $summary[$type] = [
                    'status' => 'error',
                    'error'  => "HTTP {$response->status} fetching {$url}",
                ];
                continue;
            }

            $doc = $response->json();
            if (!is_array($doc)) {
                $summary[$type] = ['status' => 'error', 'error' => 'Response body is not valid JSON'];
                continue;
            }

            $fetched = $this->distill($type, $doc);

            // Merge with existing file: start from existing endpoints+notes, then overlay
            // fetched endpoints (preserving any endpoint the fetch omitted, e.g. 'extract').
            $outPath = rtrim($outDir, '/') . '/' . $type . '.json';
            $caps = $fetched;
            if (is_file($outPath)) {
                $existing = json_decode((string) file_get_contents($outPath), true);
                if (is_array($existing)) {
                    // Preserve endpoints not present in the fetched spec.
                    foreach ($existing as $key => $val) {
                        if ($key === 'notes') {
                            // Always carry notes forward.
                            $caps['notes'] = $val;
                        } elseif (!isset($caps[$key])) {
                            // Endpoint missing from fetch — keep the existing definition.
                            $caps[$key] = $val;
                        }
                        // Endpoint present in both: fetched version wins (already in $caps).
                    }
                }
            }

            file_put_contents($outPath, json_encode($caps, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n");

            $summary[$type] = ['status' => 'ok', 'endpoints' => array_keys($caps)];
        }

        return $summary;
    }

    /**
     * Generic OpenAPI distiller.
     *
     * Reads paths.<path>.<method>.parameters[] with in=query,
     * groups by a normalised endpoint label, and records each param's
     * allowed enum values or a short type-hint string.
     *
     * @param  array<mixed> $doc  Parsed OpenAPI document
     * @return array<string, array{params: array<string, mixed>}>
     */
    public function distill(string $type, array $doc): array
    {
        $endpoints = [];

        $paths = $doc['paths'] ?? [];
        if (!is_array($paths)) {
            return $endpoints;
        }

        foreach ($paths as $path => $pathItem) {
            if (!is_array($pathItem)) {
                continue;
            }

            $label = $this->endpointLabel((string) $path);

            foreach ($pathItem as $method => $operation) {
                if (!is_array($operation)) {
                    continue;
                }

                $parameters = $operation['parameters'] ?? [];
                if (!is_array($parameters)) {
                    continue;
                }

                foreach ($parameters as $param) {
                    if (!is_array($param)) {
                        continue;
                    }
                    if (($param['in'] ?? '') !== 'query') {
                        continue;
                    }

                    $name   = (string) ($param['name'] ?? '');
                    if ($name === '') {
                        continue;
                    }

                    $schema = $param['schema'] ?? [];
                    if (!is_array($schema)) {
                        $schema = [];
                    }

                    if (isset($schema['enum']) && is_array($schema['enum'])) {
                        $value = $schema['enum'];
                    } else {
                        $value = (string) ($schema['type'] ?? 'string');
                    }

                    $endpoints[$label]['params'][$name] = $value;
                }
            }
        }

        return $endpoints;
    }

    /**
     * Map an OpenAPI path to a short endpoint label.
     * /serp → 'serp', /scrape → 'scrape', /extract → 'extract', /crawl → 'crawl'.
     * Anything else: trim leading slash.
     */
    private function endpointLabel(string $path): string
    {
        $trimmed = ltrim($path, '/');

        // Known canonical labels (exact or starts-with match on the first segment).
        $first = strtok($trimmed, '/');
        if ($first === false) {
            $first = $trimmed;
        }

        return match ($first) {
            'serp', 'scrape', 'extract', 'crawl' => $first,
            default => $trimmed !== '' ? $trimmed : $path,
        };
    }
}

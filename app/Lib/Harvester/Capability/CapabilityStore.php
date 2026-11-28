<?php
namespace App\Lib\Harvester\Capability;

use App\Lib\Harvester\Knowledge\UjeebuKnowledge;
use App\Lib\Harvester\Provider\ProviderInstance;

/**
 * Loads per-provider capability JSON and renders a compact, prompt-ready
 * summary filtered to the providers a job actually uses.
 */
final class CapabilityStore
{
    private function __construct(private readonly array $byType) {}

    /**
     * Load capability files from a directory.
     * Each *.json file is keyed by its basename (without extension) = provider type.
     */
    public static function fromDir(string $dir): self
    {
        if (!is_dir($dir)) {
            return new self([]);
        }

        $byType = [];
        foreach (glob($dir . '/*.json') as $path) {
            $type    = pathinfo($path, PATHINFO_FILENAME);
            $decoded = json_decode((string) file_get_contents($path), true);
            if (is_array($decoded)) {
                $byType[$type] = $decoded;
            }
        }

        return new self($byType);
    }

    /** Build a store directly from an array (useful in tests / programmatic use). */
    public static function fromArray(array $byType): self
    {
        return new self($byType);
    }

    /**
     * Return capability data for the distinct provider types present in $instances,
     * in first-seen order, skipping any type that has no capability file.
     *
     * @param  ProviderInstance[] $instances
     * @return array<string, mixed>  provider-type => capability array
     */
    public function forInstances(array $instances): array
    {
        $seen  = [];
        $types = [];
        foreach ($instances as $inst) {
            if (!isset($seen[$inst->type])) {
                $seen[$inst->type] = true;
                $types[]           = $inst->type;
            }
        }

        // Preserve first-seen order while intersecting with known types.
        $result = [];
        foreach ($types as $type) {
            if (array_key_exists($type, $this->byType)) {
                $result[$type] = $this->byType[$type];
            }
        }

        return $result;
    }

    /**
     * Render a compact, LLM-readable capability summary for the given instances.
     *
     * Format per endpoint:
     *   <type>.<endpoint> params: key[v1,v2], key2; ...
     * Notes section appended when present.
     *
     * With a knowledge base, Ujeebu is described by it (UjeebuKnowledge::promptText for the
     * objective's category) instead of its hand-written capability file.
     *
     * @param  ProviderInstance[] $instances
     */
    public function promptText(array $instances, ?UjeebuKnowledge $knowledge = null, string $objective = ''): string
    {
        $caps  = $this->forInstances($instances);
        $lines = [];
        if ($knowledge !== null && in_array('ujeebu', array_map(static fn($i) => $i->type, $instances), true)) {
            $caps = ['ujeebu' => null] + $caps;
        }

        foreach ($caps as $type => $endpoints) {
            if ($type === 'ujeebu' && $knowledge !== null) {
                $lines[] = 'ujeebu:';
                foreach (explode("\n", $knowledge->promptText($knowledge->inferCategory($objective))) as $l) {
                    $lines[] = '  ' . $l;
                }
                continue;
            }
            foreach ($endpoints as $endpoint => $def) {
                if ($endpoint === 'notes') {
                    continue;
                }

                $params = $def['params'] ?? [];
                $parts  = [];
                foreach ($params as $key => $spec) {
                    if (is_array($spec)) {
                        $parts[] = $key . '[' . implode(',', array_map('strval', $spec)) . ']';
                    } else {
                        $parts[] = $key . '(' . $spec . ')';
                    }
                }

                $line = $type . '.' . $endpoint;
                if ($parts) {
                    $line .= ' params: ' . implode(', ', $parts);
                }
                $lines[] = $line;
            }

            // Append notes if present.
            if (isset($endpoints['notes']) && is_array($endpoints['notes'])) {
                foreach ($endpoints['notes'] as $subject => $note) {
                    $lines[] = '  note[' . $subject . ']: ' . $note;
                }
            }
        }

        return implode("\n", $lines);
    }
}

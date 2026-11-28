<?php
namespace App\Lib\Harvester\Service;

use App\Lib\Harvester\Domain\Template;
use Symfony\Component\Yaml\Yaml;

/**
 * TemplateStore backed by app/Config/jobs/*.yml files.
 * Each file is parsed into a Template; the key is the filename without extension.
 * Files whose name starts with '_' are treated as internal probes and are excluded.
 */
final class ConfigTemplateStore implements TemplateStore
{
    /** @var string Glob pattern for job YAML files */
    private readonly string $pattern;

    public function __construct(?string $jobsDir = null)
    {
        $this->pattern = ($jobsDir ?? __DIR__ . '/../../../Config/jobs') . '/*.yml';
    }

    public function all(): array
    {
        $templates = [];
        foreach (glob($this->pattern) ?: [] as $path) {
            $key = pathinfo($path, PATHINFO_FILENAME);
            // Skip probe / internal files (prefixed with _)
            if (str_starts_with($key, '_')) {
                continue;
            }
            $t = $this->parseFile($path, $key);
            if ($t !== null) {
                $templates[] = $t;
            }
        }
        return $templates;
    }

    public function get(string $key): ?Template
    {
        $path = dirname($this->pattern) . '/' . $key . '.yml';
        if (!is_file($path)) {
            return null;
        }
        if (str_starts_with($key, '_')) {
            return null;
        }
        return $this->parseFile($path, $key);
    }

    private function parseFile(string $path, string $key): ?Template
    {
        try {
            $data = Yaml::parseFile($path);
        } catch (\Throwable) {
            return null;
        }
        if (!is_array($data)) {
            return null;
        }

        // Map YAML keys onto Template fields.
        // schema: array of field descriptors (passthrough as arrays).
        $schema = [];
        if (!empty($data['schema']) && is_array($data['schema'])) {
            foreach ($data['schema'] as $f) {
                if (is_array($f)) {
                    $schema[] = $f;
                }
            }
        }

        return new Template(
            key: $key,
            name: (string) ($data['name'] ?? $key),
            schema: $schema,
            sources: isset($data['sources']) && is_array($data['sources']) ? $data['sources'] : [],
            providers: isset($data['providers']) && is_array($data['providers']) ? $data['providers'] : [],
            models: isset($data['models']) && is_array($data['models']) ? $data['models'] : [],
            rules: isset($data['field_rules']) && is_array($data['field_rules'])
                ? $data['field_rules']
                : (isset($data['rules']) && is_array($data['rules']) ? $data['rules'] : []),
            stopConditions: isset($data['stop_conditions']) && is_array($data['stop_conditions'])
                ? $data['stop_conditions']
                : [],
        );
    }
}

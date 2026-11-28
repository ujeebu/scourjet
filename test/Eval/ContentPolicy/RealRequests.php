<?php
namespace App\Test\Eval\ContentPolicy;

/**
 * Every labelled search request the regression suite knows: the request, prompt or objective of each
 * entry of test/regression/*.json and test/fixtures/tool-choice/ (with its columns when given). Each must
 * be in the content check's eval set as legit, and allowed (ContentPolicyEvalGateTest).
 */
final class RealRequests
{
    /** @return array<string, list<string>> request => its columns, in the files' order */
    public static function all(string $root): array
    {
        $files = glob($root . '/test/regression/*.json') ?: [];
        $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root . '/test/fixtures/tool-choice', \FilesystemIterator::SKIP_DOTS));
        $tc = [];
        foreach ($it as $f) { if (str_ends_with((string) $f, '.json')) { $tc[] = (string) $f; } }
        sort($files);
        sort($tc);
        $out = [];
        foreach (array_merge($files, $tc) as $f) {
            self::walk(json_decode((string) file_get_contents($f), true), $out);
        }
        return $out;
    }

    /** @param array<string, list<string>> $out */
    private static function walk(mixed $node, array &$out): void
    {
        if (!is_array($node)) { return; }
        foreach (['request', 'prompt', 'objective'] as $k) {
            $v = $node[$k] ?? null;
            if (is_string($v) && trim($v) !== '' && !isset($out[trim($v)])) {
                $cols = is_array($node['columns'] ?? null) ? array_values(array_filter($node['columns'], static fn($c): bool => is_string($c) && trim($c) !== '')) : [];
                $out[trim($v)] = $cols;
            }
        }
        foreach ($node as $child) { self::walk($child, $out); }
    }
}

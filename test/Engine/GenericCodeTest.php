<?php

declare(strict_types=1);

namespace App\Test\Engine;

use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

final class GenericCodeTest extends TestCase
{
    /**
     * @covers-rule R10
     */
    public function test_engine_code_names_no_host_country_or_use_case(): void
    {
        $root = dirname(__DIR__, 2) . '/app/Lib/Engine';
        $countries = array_values(array_filter(array_map('trim', file(__DIR__ . '/fixtures/countries.txt'))));
        $patterns = [
            '/[a-z0-9-]+\.(?:com|fr|ma|de|es|org|net|io|co\.uk)\b/i',
            '/(?<![\p{L}\p{N}])(?:dentist|conference|agency)(?![\p{L}\p{N}])/iu',
            '/(?<![\p{L}\p{N}])(?:' . implode('|', array_map(fn ($c) => preg_quote($c, '/'), $countries)) . ')(?![\p{L}\p{N}])/iu',
        ];
        $hits = [];
        $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, RecursiveDirectoryIterator::SKIP_DOTS));
        foreach ($files as $file) {
            if ($file->getExtension() !== 'php') {
                continue;
            }
            foreach (token_get_all((string) file_get_contents($file->getPathname())) as $t) {
                if (!is_array($t) || !in_array($t[0], [T_CONSTANT_ENCAPSED_STRING, T_ENCAPSED_AND_WHITESPACE], true)) {
                    continue;
                }
                foreach ($patterns as $p) {
                    if (preg_match($p, $t[1]) === 1) {
                        $hits[] = substr($file->getPathname(), strlen(dirname(__DIR__, 2)) + 1) . ':' . $t[2] . ': ' . trim($t[1]);
                        break;
                    }
                }
            }
        }
        $this->assertSame([], $hits, "Engine code must name no host, country or use case:\n" . implode("\n", $hits));
    }

    public function test_a_path_to_a_data_file_is_not_taken_for_a_host(): void
    {
        $host = '/[a-z0-9-]+\.(?:com|fr|ma|de|es|org|net|io|co\.uk)\b/i';
        foreach (['app/Config/engine/prices.json', 'engine/shared_hosts.dat', 'x.json', 'a.dat'] as $path) {
            $this->assertSame(0, preg_match($host, $path), $path);
        }
        $this->assertSame(1, preg_match($host, "'acme.fr'"));
    }
}

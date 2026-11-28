<?php

declare(strict_types=1);

namespace App\Test\Support;

use App\Lib\LocalModels\ModelsClient;

/**
 * The models sidecar in a test: answers from the test's own rules, never a network. By default embed() gives each text a
 * vector of its character trigrams (lowercased, accents kept), so a text and its near copy are close and unrelated ones far;
 * rerank() scores a document by the share of the query's words it holds; gliner() finds nothing. A test sets its own with
 * embedWith(), rerankWith(), glinerWith(), or makes the sidecar down(). Every call is kept in $calls.
 */
final class FakeModels implements ModelsClient
{
    /** @var list<array{0: string, 1: mixed}> each call: its kind and its input */
    public array $calls = [];
    private ?\Closure $embed = null;
    private ?\Closure $rerank = null;
    private ?\Closure $gliner = null;
    private string $down = '';
    private string $failure = '';

    /** @param \Closure(string): list<float> $fn a text's vector (normalized here) */
    public function embedWith(\Closure $fn): self
    {
        $this->embed = $fn;
        return $this;
    }

    /** @param \Closure(string, string): float $fn query, document => score */
    public function rerankWith(\Closure $fn): self
    {
        $this->rerank = $fn;
        return $this;
    }

    /** @param \Closure(string, array): array $fn text, labels => that text's result (entities, relations) */
    public function glinerWith(\Closure $fn): self
    {
        $this->gliner = $fn;
        return $this;
    }

    /** Every call answers null from now on, failing for $why. */
    public function down(string $why = 'connection refused'): self
    {
        $this->down = $why;
        return $this;
    }

    public function embed(array $texts, ?string $instruction = null): ?array
    {
        $this->calls[] = ['embed', $texts];
        if ($this->down !== '') { return $this->fail(); }
        $this->failure = '';
        return array_map(fn(string $t): array => self::unit($this->embed !== null ? ($this->embed)($t) : self::trigrams($t)), array_map('strval', $texts));
    }

    public function rerank(string $query, array $documents, ?string $instruction = null): ?array
    {
        $this->calls[] = ['rerank', [$query, $documents]];
        if ($this->down !== '') { return $this->fail(); }
        $this->failure = '';
        return array_map(fn(string $d): float => $this->rerank !== null ? (float) ($this->rerank)($query, $d) : self::overlap($query, $d), array_map('strval', $documents));
    }

    public function gliner(array $texts, array $entities, array $relations = [], float $threshold = 0.5): ?array
    {
        $this->calls[] = ['gliner', [$texts, $entities, $relations]];
        if ($this->down !== '') { return $this->fail(); }
        $this->failure = '';
        return array_map(fn(string $t): array => $this->gliner !== null ? ($this->gliner)($t, $entities) : ['entities' => []], array_map('strval', $texts));
    }

    public function lastFailure(): string
    {
        return $this->failure;
    }

    /** The calls of one kind. @return list<mixed> */
    public function callsOf(string $kind): array
    {
        return array_values(array_map(static fn(array $c): mixed => $c[1], array_filter($this->calls, static fn(array $c): bool => $c[0] === $kind)));
    }

    private function fail(): null
    {
        $this->failure = $this->down;
        return null;
    }

    /** @return list<float> a text's character trigrams hashed into 64 buckets */
    public static function trigrams(string $text): array
    {
        $v = array_fill(0, 64, 0.0);
        $t = ' ' . mb_strtolower(trim($text)) . ' ';
        $n = mb_strlen($t);
        for ($i = 0; $i + 3 <= $n; $i++) { $v[crc32(mb_substr($t, $i, 3)) % 64] += 1.0; }
        return $v;
    }

    /** @param list<float> $v @return list<float> */
    private static function unit(array $v): array
    {
        $norm = sqrt(array_sum(array_map(static fn(float $x): float => $x * $x, $v)));
        return $norm > 0 ? array_map(static fn(float $x): float => $x / $norm, $v) : $v;
    }

    private static function overlap(string $query, string $doc): float
    {
        $q = array_unique(preg_split('/\W+/u', mb_strtolower($query), -1, PREG_SPLIT_NO_EMPTY) ?: []);
        if ($q === []) { return 0.0; }
        $d = array_flip(preg_split('/\W+/u', mb_strtolower($doc), -1, PREG_SPLIT_NO_EMPTY) ?: []);
        return count(array_filter($q, static fn(string $w): bool => isset($d[$w]))) / count($q);
    }
}

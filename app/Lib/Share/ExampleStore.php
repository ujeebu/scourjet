<?php

namespace App\Lib\Share;

use App\Lib\Account\JsonFile;

/**
 * The public examples' files (design sections 5 and 6): <storage>/examples/<slug>.json, one per example, at the storage's
 * root. An example: {v, slug, title, intro, review_by (Y-m-d), status ('draft' or 'live'), dataset, workspace, created,
 * updated, published (the first time it went live, or null), sites_checked ({by, at} when an admin ticked that the sites'
 * terms allow showing these facts, or null), copy (FrozenCopy's)}. A slug is checked before any path is built from it.
 *
 * A live example past its review-by date stays reachable but needs review: noindex, out of the gallery and the sitemap.
 */
final class ExampleStore
{
    public const SLUG = '/^[a-z0-9]+(?:-[a-z0-9]+)*$/';
    public const SLUG_MAX = 64;
    public const DRAFT = 'draft';
    public const LIVE = 'live';

    public function __construct(private readonly string $root) {}

    /** Under the install's storage (SCOURJET_STORAGE, else storage/scourjet). */
    public static function installed(): self
    {
        return self::in((string) (getenv('SCOURJET_STORAGE') ?: dirname(__DIR__, 3) . '/storage/scourjet'));
    }

    public static function in(string $storageDir): self
    {
        return new self(rtrim($storageDir, '/') . '/examples');
    }

    public static function validSlug(mixed $slug): bool
    {
        return is_string($slug) && strlen($slug) <= self::SLUG_MAX && preg_match(self::SLUG, $slug) === 1;
    }

    /** A slug made of a title: lower-case letters and digits joined by hyphens, at most SLUG_MAX, cut between two words. */
    public static function slugOf(string $title): string
    {
        $t = strtolower((string) preg_replace('/[^A-Za-z0-9]+/', '-', (string) iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $title)));
        $t = trim($t, '-');
        if (strlen($t) <= self::SLUG_MAX) { return $t; }
        $cut = substr($t, 0, self::SLUG_MAX + 1);
        $at = strrpos($cut, '-');
        return rtrim($at !== false && $at > 0 ? substr($cut, 0, $at) : substr($t, 0, self::SLUG_MAX), '-');
    }

    /** @return ?array<string, mixed> */
    public function get(string $slug): ?array
    {
        if (!self::validSlug($slug) || !is_file($this->file($slug))) { return null; }
        $d = json_decode((string) @file_get_contents($this->file($slug)), true);
        return is_array($d) && ($d['slug'] ?? null) === $slug ? $d : null;
    }

    public function exists(string $slug): bool
    {
        return self::validSlug($slug) && is_file($this->file($slug));
    }

    /** @param array<string, mixed> $example */
    public function put(array $example): void
    {
        $slug = (string) ($example['slug'] ?? '');
        if (!self::validSlug($slug)) { throw new \InvalidArgumentException('not an example slug'); }
        (new JsonFile($this->file($slug), true))->update(static fn(array $d): array => $example);
    }

    /** Every example, most recently changed first. @return list<array<string, mixed>> */
    public function all(): array
    {
        $out = [];
        foreach (glob($this->root . '/*.json') ?: [] as $f) {
            $ex = $this->get(basename($f, '.json'));
            if ($ex !== null) { $out[] = $ex; }
        }
        usort($out, static fn(array $a, array $b): int => strcmp((string) ($b['updated'] ?? ''), (string) ($a['updated'] ?? '')));
        return $out;
    }

    /** The gallery and the sitemap: live examples not past their review-by date, most recently changed first. @return list<array<string, mixed>> */
    public function listed(int $now): array
    {
        return array_values(array_filter($this->all(), static fn(array $ex): bool => self::isLive($ex) && !self::needsReview($ex, $now)));
    }

    /** @param array<string, mixed> $ex */
    public static function isLive(array $ex): bool
    {
        return ($ex['status'] ?? '') === self::LIVE;
    }

    /** True once the review-by day has passed (the page turns noindex and leaves the gallery and the sitemap). @param array<string, mixed> $ex */
    public static function needsReview(array $ex, int $now): bool
    {
        $by = (string) ($ex['review_by'] ?? '');
        return $by === '' || $by < gmdate('Y-m-d', $now);
    }

    private function file(string $slug): string
    {
        return $this->root . '/' . $slug . '.json';
    }
}

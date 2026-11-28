<?php

namespace App\Lib\Share;

/**
 * The admin's example form (/admin/examples): a title, the address (slug, fixed once made), a short plain-text intro (at
 * most examples.intro_chars), a review-by date, and the tick "I checked that these sites' terms allow showing these facts"
 * that Publish (and Update of a live example: its sites may have changed) needs. Read from a POST, checked, and what the
 * page shows again when it is refused.
 */
final class ExampleForm
{
    public const TITLE_MAX = 120;

    public function __construct(
        public readonly string $title,
        public readonly string $slug,
        public readonly string $intro,
        public readonly string $reviewBy,
        public readonly bool $sitesOk,
    ) {}

    /** @param array<string, mixed> $post */
    public static function fromPost(array $post, string $slug = ''): self
    {
        $text = static fn(string $k): string => is_scalar($post[$k] ?? null) ? trim(str_replace(["\r\n", "\r"], "\n", (string) $post[$k])) : '';
        return new self(
            (string) preg_replace('/\s+/u', ' ', $text('title')),
            $slug !== '' ? $slug : strtolower($text('slug')),
            (string) preg_replace("/\n{3,}/", "\n\n", $text('intro')),
            $text('review_by'),
            !empty($post['sites_ok']),
        );
    }

    /** A new example's first values: the request as its title, the address made of it, the review-by date $days on. */
    public static function forNew(string $request, int $now, int $days): self
    {
        $title = mb_substr(trim((string) preg_replace('/\s+/u', ' ', $request)), 0, self::TITLE_MAX);
        return new self($title, ExampleStore::slugOf($title), '', gmdate('Y-m-d', $now + $days * 86400), false);
    }

    /** A stored example's values; its tick shows when every site of its rows was checked. @param array<string, mixed> $ex */
    public static function of(array $ex): self
    {
        return new self((string) ($ex['title'] ?? ''), (string) ($ex['slug'] ?? ''), (string) ($ex['intro'] ?? ''), (string) ($ex['review_by'] ?? ''),
            is_array($ex['sites_checked'] ?? null) && self::uncheckedSites($ex, (array) ($ex['copy'] ?? [])) === []);
    }

    /**
     * The sites of $copy's rows the example's last tick did not cover (all of them when it was never ticked).
     * @param array<string, mixed> $ex @param array<string, mixed> $copy @return list<string>
     */
    public static function uncheckedSites(array $ex, array $copy): array
    {
        $checked = is_array($ex['sites_checked'] ?? null) ? array_map('strval', (array) ($ex['sites_checked']['sites'] ?? [])) : [];
        return array_values(array_diff(array_map('strval', (array) ($copy['sites'] ?? [])), $checked));
    }

    /**
     * What is wrong, by field ('' none): title, slug (only for a new example, $taken: another example has it), intro,
     * review_by, sites_ok (when $needsSites).
     * @return array<string, string>
     */
    public function errors(int $introMax, bool $needsSites, ?bool $taken = null): array
    {
        $e = [];
        if ($this->title === '') { $e['title'] = 'Give the example a title.'; }
        elseif (mb_strlen($this->title) > self::TITLE_MAX) { $e['title'] = 'Keep the title to ' . self::TITLE_MAX . ' characters or fewer.'; }
        if ($taken !== null) {
            if (!ExampleStore::validSlug($this->slug)) { $e['slug'] = 'Use lower-case letters, digits and single hyphens, at most ' . ExampleStore::SLUG_MAX . '.'; }
            elseif ($taken) { $e['slug'] = 'Another example has this address.'; }
        }
        if (mb_strlen($this->intro) > $introMax) { $e['intro'] = 'Keep the intro to ' . $introMax . ' characters or fewer.'; }
        $d = \DateTimeImmutable::createFromFormat('!Y-m-d', $this->reviewBy, new \DateTimeZone('UTC'));
        if ($d === false || $d->format('Y-m-d') !== $this->reviewBy) { $e['review_by'] = 'Pick the date to review it by.'; }
        if ($needsSites && !$this->sitesOk) { $e['sites_ok'] = 'Tick this once you have checked the sites.'; }
        return $e;
    }
}

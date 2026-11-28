<?php
namespace App\Lib\Harvester\Knowledge;

/** One Ujeebu extraction recipe (a named bundle of extract rules + settings for a page type). */
final class Recipe
{
    private ?string $regex = null;

    /**
     * @param list<string> $fields
     * @param array<string,mixed> $settings
     */
    public function __construct(
        public readonly string $name,
        public readonly string $domain,
        public readonly string $pageType,
        public readonly ?string $urlPattern,
        public readonly array $fields,
        public readonly array $settings,
        public readonly int $credits,
        /** @var list<string> the field names of one item of its answer ("results[].title" → title) */
        public readonly array $itemFields = [],
    ) {}

    /** @param array<string,mixed> $a one entry of recipes.json */
    public static function fromFeed(array $a): ?self
    {
        $name = (string) ($a['recipe'] ?? '');
        if ($name === '') {
            return null;
        }
        $pattern = isset($a['url_pattern']) && is_string($a['url_pattern']) && $a['url_pattern'] !== '' ? $a['url_pattern'] : null;
        return new self(
            $name,
            strtolower((string) ($a['domain'] ?? '')),
            (string) ($a['page_type'] ?? ''),
            $pattern,
            array_values(array_map('strval', (array) ($a['fields'] ?? $a['example_fields'] ?? []))),
            is_array($a['settings'] ?? null) ? $a['settings'] : [],
            (int) ($a['credits'] ?? 0),
            self::leafNames((array) ($a['example_fields'] ?? [])),
        );
    }

    /** @param array<mixed> $paths e.g. ["results[].title", "job.company"] @return list<string> e.g. [title, company] */
    private static function leafNames(array $paths): array
    {
        $out = [];
        foreach ($paths as $p) {
            $leaf = strtolower((string) preg_replace('/^.*[.\]]/', '', (string) $p));
            if ($leaf !== '' && !in_array($leaf, $out, true)) {
                $out[] = $leaf;
            }
        }
        return $out;
    }

    /**
     * Scheme and a leading "www." are ignored; literal parts are quoted and every {placeholder}
     * matches one URL segment/value. A pattern may be followed by more path or query.
     */
    public function matches(string $url): bool
    {
        if ($this->urlPattern === null) {
            return false;
        }
        $this->regex ??= $this->compile($this->urlPattern);
        return preg_match($this->regex, self::normalize($url)) === 1;
    }

    /** Length of the literal prefix before the first placeholder: longer means more specific. */
    public function specificity(): int
    {
        if ($this->urlPattern === null) {
            return 0;
        }
        $p = self::normalize($this->urlPattern);
        $pos = strpos($p, '{');
        return $pos === false ? strlen($p) : $pos;
    }

    private static function normalize(string $url): string
    {
        $u = preg_replace('#^[a-z][a-z0-9+.-]*://#i', '', trim($url)) ?? $url;
        $u = preg_replace('#^www\.#i', '', $u) ?? $u;
        return strtolower($u);
    }

    private function compile(string $pattern): string
    {
        $p = rtrim(self::normalize($pattern), '/');
        $parts = preg_split('/(\{[^}]*\})/', $p, -1, PREG_SPLIT_DELIM_CAPTURE | PREG_SPLIT_NO_EMPTY) ?: [];
        $re = '';
        foreach ($parts as $part) {
            $re .= ($part[0] === '{') ? '[^/?#&]+' : preg_quote($part, '~');
        }
        return '~^' . $re . '(?:[/?#&].*)?$~i';
    }
}

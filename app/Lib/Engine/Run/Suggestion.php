<?php

declare(strict_types=1);

namespace App\Lib\Engine\Run;

/**
 * One change a reconsideration suggested that code does not apply on its own (ChangeSort; source-selection 6.3: a new search
 * type, place, language or site, a source the person named, one code does not show dead, searches past the cap), typed so
 * that accepting it can apply it in code (Reconsider::beforeRound), never by the model:
 * - searches: new searches, as a family's (its tool, language and place copied) or of a search type, language and place;
 * - site: a site's page to read, as a listing;
 * - leave: stop a family of sources;
 * - note: anything else (a column, a criterion): words for the person, who may send them as a change of their own.
 * Its id is the hash of what it does, so the same suggestion is stored once however often it is made.
 */
final class Suggestion
{
    public const SEARCHES = 'searches';
    public const SITE = 'site';
    public const LEAVE = 'leave';
    public const NOTE = 'note';

    /** The search types a suggested search may be of (Cursor::forInput's, Family::searchType's). */
    public const SEARCH_TYPES = ['search', 'maps', 'news', 'jobs'];

    /** Each search type in words, as a card says it. */
    private const SEARCH_WORDS = ['search' => 'the web', 'maps' => 'Maps', 'news' => 'News', 'jobs' => 'Jobs'];

    /** The usual languages by name, when the intl extension cannot say one. */
    private const LANGUAGES = ['en' => 'English', 'fr' => 'French', 'es' => 'Spanish', 'de' => 'German', 'it' => 'Italian', 'pt' => 'Portuguese', 'nl' => 'Dutch', 'ar' => 'Arabic'];

    /**
     * @param array<string, mixed> $payload what applying it needs: family, queries, search_type, lang, place, url
     */
    private function __construct(
        public readonly string $kind,
        public readonly string $label,
        public readonly string $why,
        public readonly string $effect,
        public readonly array $payload,
    ) {}

    /**
     * New searches. With $family (a family of this run that holds an approved search) they copy its tool, language and
     * place; else they are of $type, in $lang, at $place.
     *
     * @param list<string> $queries
     */
    public static function searches(array $queries, string $why, string $effect, ?string $family = null, string $type = 'search', string $lang = '', string $place = '', string $familyLabel = ''): ?self
    {
        $queries = array_values(array_unique(array_filter(array_map(static fn($q): string => mb_substr(trim((string) $q), 0, 160), $queries), 'strlen')));
        $type = strtolower(trim($type));
        if ($queries === [] || ($family === null && !in_array($type, self::SEARCH_TYPES, true))) { return null; }
        $lang = strtolower(trim($lang));
        $shown = implode(', ', array_slice($queries, 0, 3));
        $more = count($queries) > 3 ? ' and ' . (count($queries) - 3) . ' more' : '';
        // How they search, in plain words: "Also search Maps in French: a, b, c and 1 more" (a family's search type and
        // language, or the ones named; a family of another tool by its label).
        if ($family !== null && preg_match('/^search:([a-z]+)(?::([a-z-]{2,8}))?$/', $family, $f) === 1) { [$type, $lang] = [$f[1], $f[2] ?? '']; }
        $in = $lang !== '' ? ' in ' . self::language($lang) : '';
        $how = $family !== null && !str_starts_with($family, 'search:') ? ($familyLabel !== '' ? ' ' . $familyLabel : '') . $in
            : ' ' . (self::SEARCH_WORDS[$type] ?? $type) . $in;
        $payload = ['queries' => $queries] + ($family !== null ? ['family' => $family]
            : ['search_type' => $type] + ($lang !== '' ? ['lang' => $lang] : []) + (trim($place) !== '' ? ['place' => mb_substr(trim($place), 0, 120)] : []));
        return new self(self::SEARCHES, 'Also search' . $how . ': ' . $shown . $more, self::cut($why), $effect, $payload);
    }

    /** A site's page to read (an http or https address), as a listing. */
    public static function site(string $url, string $why, string $effect): ?self
    {
        $url = trim($url);
        if (preg_match('~^https?://[^\s/?#]+~i', $url) !== 1 || mb_strlen($url) > 500) { return null; }
        $host = Family::bare((string) parse_url($url, PHP_URL_HOST));
        return new self(self::SITE, 'Read ' . $host . "'s pages", self::cut($why), $effect, ['url' => $url]);
    }

    /** Stop a family of sources of this run (its key, as ActionModel keys it, and its words). */
    public static function leave(string $family, string $familyLabel, string $why, string $effect): self
    {
        // A search family in words ("Stop news searches in French"), any other by its label ("Stop reading example.com's pages").
        $label = preg_match('/^search:([a-z]+)(?::([a-z-]{2,8}))?$/', $family, $f) === 1
            ? 'Stop ' . ($f[1] === 'search' ? 'web' : $f[1]) . ' searches' . (($f[2] ?? '') !== '' ? ' in ' . self::language($f[2]) : '')
            : 'Stop reading ' . $familyLabel;
        return new self(self::LEAVE, $label, self::cut($why), $effect, ['family' => $family, 'family_label' => $familyLabel]);
    }

    /** A language code in words ("fr": "French"), the code itself when it has no name. */
    private static function language(string $code): string
    {
        if (isset(self::LANGUAGES[$code])) { return self::LANGUAGES[$code]; }
        if (!class_exists(\Locale::class)) { return $code; }
        $name = \Locale::getDisplayLanguage($code, 'en');
        return is_string($name) && $name !== '' && strcasecmp($name, $code) !== 0 ? $name : $code;
    }

    /** Anything else, in words. */
    public static function note(string $what, string $why): ?self
    {
        $what = mb_substr(trim($what), 0, 200);
        return $what === '' ? null : new self(self::NOTE, $what, self::cut($why), '', []);
    }

    /** What it does, as its id: the same suggestion made twice is one. */
    public function id(): string
    {
        return substr(hash('sha256', (string) json_encode([$this->kind, $this->payload, $this->kind === self::NOTE ? mb_strtolower($this->label) : ''])), 0, 12);
    }

    /** Whether accepting it applies it in code (a note is the person's to send as a change). */
    public function appliable(): bool
    {
        return $this->kind !== self::NOTE;
    }

    /** @return array{id: string, kind: string, label: string, why: string, effect: string} + its payload */
    public function toArray(): array
    {
        return ['id' => $this->id(), 'kind' => $this->kind, 'label' => $this->label, 'why' => $this->why, 'effect' => $this->effect] + $this->payload;
    }

    private static function cut(string $why): string
    {
        return mb_substr(trim($why), 0, 200);
    }
}

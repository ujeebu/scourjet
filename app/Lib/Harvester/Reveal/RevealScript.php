<?php
namespace App\Lib\Harvester\Reveal;

/**
 * The reveal script (app/Config/reveal/reveal.js, static and reviewed) with its one JSON object
 * of data: the recipe, the phrase lists and the limits, put in place of the script's CONFIG
 * marker. Nothing from a recipe ever becomes code: it is a JSON value, encoded so that it cannot
 * leave its place (tags, quotes and line separators escaped).
 *
 * The script writes its results into the page as <script type="application/json" id="sj-reveal">;
 * results() reads them back from the page HTML.
 */
final class RevealScript
{
    public const MARKER = '/*SJ_REVEAL_CONFIG*/{}';
    /** Per click and whole-phase limits (milliseconds), and the response capture caps. */
    public const LIMITS = ['per_click_ms' => 5000, 'total_ms' => 20000, 'settle_ms' => 300, 'capture_max' => 10, 'capture_chars' => 65536];

    public static function path(): string
    {
        return dirname(__DIR__, 3) . '/Config/reveal/reveal.js';
    }

    /**
     * @param array<string,int> $limits overrides of LIMITS
     * @param ?string $nonce the run's nonce (hex): the script's marker is #sj-reveal-<nonce>
     */
    public static function build(RevealRecipe $recipe, RevealVocabulary $vocabulary, array $limits = [], ?string $source = null, ?string $nonce = null): string
    {
        if ($nonce !== null && preg_match('/^[a-f0-9]{8,64}$/', $nonce) !== 1) {
            throw new \InvalidArgumentException('a reveal nonce is 8 to 64 hex characters');
        }
        $script = $source ?? (string) file_get_contents(self::path());
        if (substr_count($script, self::MARKER) !== 1) {
            throw new \RuntimeException('the reveal script must hold its CONFIG marker exactly once');
        }
        $config = [
            'recipe' => $recipe->scriptConfig(),
            'vocab' => $vocabulary->scriptConfig($recipe->kinds),
            'limits' => array_intersect_key($limits, self::LIMITS) + self::LIMITS,
        ] + ($nonce !== null ? ['nonce' => $nonce] : []);
        $json = json_encode($config, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        return str_replace(self::MARKER, $json, $script);
    }

    /** A fresh nonce for one reveal. */
    public static function nonce(): string
    {
        return bin2hex(random_bytes(8));
    }

    /** The marker's element id for $nonce. */
    public static function markerId(?string $nonce): string
    {
        return 'sj-reveal' . ($nonce !== null ? '-' . $nonce : '');
    }

    /**
     * The results the script wrote into the page, or null when the page holds none (the script
     * did not run, or the page was left by a click). With $nonce only the marker of that run
     * counts (a page cannot forge it); the last such marker is read. Captured responses are
     * redacted again here (query strings, secret-named values).
     *
     * @return array{state: string, log: list<array<string,mixed>>, captured: list<array<string,mixed>>, flags: array<string,mixed>, clicks: int, ms: int, others: list<array<string,mixed>>}|null
     */
    public static function results(string $html, ?string $nonce = null): ?array
    {
        $id = $nonce !== null ? preg_quote(self::markerId($nonce), '#') : 'sj-reveal(?:-[a-f0-9]{8,64})?';
        if (!preg_match_all('#<script\b(?=[^>]*\bid\s*=\s*["\']?' . $id . '["\'\s>])[^>]*>(.*?)</script>#is', $html, $all, PREG_SET_ORDER)) {
            return null;
        }
        $m = end($all);
        $data = json_decode(trim($m[1]), true);
        if (!is_array($data)) {
            return null;
        }
        return [
            'state' => (string) ($data['state'] ?? ''),
            'log' => array_values(array_filter((array) ($data['log'] ?? []), 'is_array')),
            'captured' => Redaction::captured(array_values(array_filter((array) ($data['captured'] ?? []), 'is_array'))),
            'flags' => (array) ($data['flags'] ?? []),
            'clicks' => (int) ($data['clicks'] ?? 0),
            'ms' => (int) ($data['ms'] ?? 0),
            'others' => array_values(array_filter((array) ($data['others'] ?? []), 'is_array')),
        ];
    }
}

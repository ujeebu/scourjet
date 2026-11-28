<?php
namespace App\Lib\Harvester\Validators;

use App\Lib\Harvester\Entity\IdentityTokens;

/**
 * A value a page shows in place of the real one (app/Config/masked_values.json): a lead site's
 * teaser, a profile behind a login. Never kept as a value (RowNormalizer); a row whose identity
 * is masked is cut, reversibly, with REASON (Service\Pass\PassRowWriter). What makes one:
 *  - MASK_RUN: a run of mask characters standing for digits or letters: "*", "•"... touching a
 *    letter or a digit ("J***n", "j***@mail.test"), or in a phone or an email anywhere; x or X
 *    touching a digit ("2125200xxxx0", "06xx"), or in a phone anywhere. A lone "X" ("Dr. X.
 *    Martin"), a size ("Model XXL") or an "xx" inside a word ("Exxon") is none;
 *  - CUT_WORD: a short value ending with "..." or "…" right after a letter ("CABINET DENTAIRE RA..."),
 *    or an identity ending so at all ("CENTRE DENTAIRE DR ..."); a text column, a value that ends
 *    after a word that ends lists ("and more..."), or an ellipsis inside a value is none;
 *  - HIDDEN: the value is only a word that says it is hidden ("hidden", "[masqué]"), or holds a
 *    phrase that says it is behind a login, a payment or a click ("Login to view phone"), in the
 *    languages of the data file;
 *  - HASHED_HOST: a site address with a hexadecimal hash glued into the words of a label ("cabden354188ef44bal.test");
 *    a label that is a hash on its own or between hyphens (a generated host) is none.
 */
final class MaskedValue
{
    public const MASK_RUN = 'mask_run';
    public const CUT_WORD = 'cut_word';
    public const HIDDEN = 'hidden';
    public const HASHED_HOST = 'hashed_host';

    /** The reason a row cut for its masked identity shows. */
    public const REASON = 'the page hides this value';

    /** The reason a row the masks leave with nothing but its name shows (a name alone is no row and no lead). */
    public const NAME_ONLY_REASON = 'the page hides its values: only the name is left';

    /** The code of that cut (notes.relevance.code). */
    public const CODE = 'masked_value';

    /** Why a host is lowered in the frontier (Frontier::lower) and noted in the host knowledge. */
    public const LOWERED = 'masked_values';

    /** Text column types: long prose, where an ellipsis is the writer's, not a cut. */
    private const TEXT_TYPES = ['text', 'markdown', 'html'];

    /** The longest value whose trailing ellipsis can be a cut word. */
    private const SHORT = 80;

    /** @var array<string, mixed>|null */
    private static ?array $data = null;

    /**
     * Why $value is masked (MASK_RUN, CUT_WORD, HIDDEN, HASHED_HOST), null when it is a value. $type: its column's type
     * (phone, email, url, string, text...); $identity: it is the row's identity (its name).
     */
    public static function why(string $value, string $type = 'string', bool $identity = false): ?string
    {
        $v = trim($value);
        if ($v === '') { return null; }
        $type = strtolower(trim($type));
        if (self::hidden($v)) { return self::HIDDEN; }
        // A link is read for its host alone: its path and query hold tokens of every shape ("…/p/5RXFQ35…").
        if (in_array($type, ['url', 'website', 'link'], true) || (preg_match('#^(https?://|www\.)#i', $v) === 1 && !str_contains($v, ' '))) {
            return self::hashedHost($v) ? self::HASHED_HOST : null;
        }
        if (self::maskRun($v, $type)) { return self::MASK_RUN; }
        if (!in_array($type, self::TEXT_TYPES, true) && self::cutWord($v, $identity)) { return self::CUT_WORD; }
        return null;
    }

    public static function is(string $value, string $type = 'string', bool $identity = false): bool
    {
        return self::why($value, $type, $identity) !== null;
    }

    /**
     * The page shows $value with a mask run glued to it ("+21252220" read from "+21252220<span>xxxx</span>"): the reader
     * took the visible part of a masked value. Looked for as written in the page's text (its tags out); a value the page
     * shows apart from any mask, or not as written, is not.
     */
    public static function maskedOnPage(string $value, string $page): bool
    {
        $v = trim($value);
        if (mb_strlen($v) < 3 || $page === '') { return false; }
        $text = str_contains($page, '<') ? (string) preg_replace('/\s+/u', ' ', html_entity_decode(strip_tags((string) preg_replace('/<(br|p|div|td|tr|li)\b[^>]*>/i', ' $0', $page)), ENT_QUOTES | ENT_HTML5, 'UTF-8')) : $page;
        $d = self::data();
        $min = max(2, (int) ($d['min_run'] ?? 2));
        $mask = implode('', array_map(static fn(string $c): string => preg_quote($c, '/'), array_map('strval', [...(array) ($d['mask_chars'] ?? []), ...(array) ($d['mask_letters'] ?? [])])));
        if ($mask === '') { return false; }
        $q = preg_quote($v, '/');
        return preg_match('/' . $q . '[' . $mask . ']{' . $min . ',}|[' . $mask . ']{' . $min . ',}' . $q . '/u', $text) === 1;
    }

    private static function maskRun(string $v, string $type): bool
    {
        $d = self::data();
        $min = max(2, (int) ($d['min_run'] ?? 2));
        $contact = in_array($type, ['phone', 'tel', 'email'], true);
        $chars = implode('', array_map(static fn(string $c): string => preg_quote($c, '/'), array_map('strval', (array) ($d['mask_chars'] ?? []))));
        if ($chars !== '' && preg_match_all('/[' . $chars . ']{' . $min . ',}/u', $v, $m, PREG_OFFSET_CAPTURE) > 0) {
            foreach ($m[0] as [$run, $at]) {
                if ($contact || self::touches($v, (int) $at, strlen($run), '/[\p{L}\p{N}]/u')) { return true; }
            }
        }
        $letters = implode('', array_map(static fn(string $c): string => preg_quote($c, '/'), array_map('strval', (array) ($d['mask_letters'] ?? []))));
        if ($letters !== '' && preg_match_all('/[' . $letters . ']{' . $min . ',}/u', $v, $m, PREG_OFFSET_CAPTURE) > 0) {
            foreach ($m[0] as [$run, $at]) {
                // A run of x in a phone stands for its digits wherever it is ("+212 5 22 xx xx xx"); elsewhere only next to a digit.
                if (in_array($type, ['phone', 'tel'], true) || self::touches($v, (int) $at, strlen($run), '/\p{N}/u')) { return true; }
            }
        }
        return false;
    }

    /** The character before or after the run (at its byte offset, of its byte length) matches $class. */
    private static function touches(string $v, int $at, int $len, string $class): bool
    {
        $before = $at > 0 ? (string) mb_substr(substr($v, 0, $at), -1) : '';
        $after = (string) mb_substr(substr($v, $at + $len), 0, 1);
        return ($before !== '' && preg_match($class, $before) === 1) || ($after !== '' && preg_match($class, $after) === 1);
    }

    private static function cutWord(string $v, bool $identity): bool
    {
        if (mb_strlen($v) > self::SHORT || preg_match('/(\.\.\.|…)$/u', $v) !== 1) { return false; }
        $body = rtrim((string) preg_replace('/(\.\.\.|…)$/u', '', $v));
        if ($body === '') { return true; }
        $words = preg_split('/[^\p{L}\p{N}.]+/u', mb_strtolower($body), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $last = (string) end($words);
        $natural = array_map('mb_strtolower', array_map('strval', (array) (self::data()['ends_naturally']['words'] ?? [])));
        if (in_array($last, $natural, true) || in_array(rtrim($last, '.'), $natural, true)) { return false; }
        // Right after a letter or a digit the ellipsis cuts a word; after a space only an identity, which never ends so.
        $glued = preg_match('/[\p{L}\p{N}](\.\.\.|…)$/u', $v) === 1;
        return $glued || $identity;
    }

    private static function hidden(string $v): bool
    {
        $folded = self::fold($v);
        $bare = trim((string) preg_replace('/^[\[(<{]+|[\])>}]+$/u', '', $folded));
        foreach (self::words('hidden_words') as $w) {
            if ($bare === $w) { return true; }
        }
        foreach (self::words('hidden_phrases') as $p) {
            if ($p !== '' && preg_match('/(^|[^\p{L}\p{N}])' . preg_quote($p, '/') . '($|[^\p{L}\p{N}])/u', $folded) === 1) { return true; }
        }
        return false;
    }

    private static function hashedHost(string $v): bool
    {
        $h = (array) (self::data()['hashed_host'] ?? []);
        $host = (string) parse_url(preg_match('#^https?://#i', $v) === 1 ? $v : 'http://' . $v, PHP_URL_HOST);
        if ($host === '') { return false; }
        $minRun = (int) ($h['min_run'] ?? 8);
        foreach (explode('.', strtolower($host)) as $label) {
            if (preg_match_all('/[0-9a-f]{' . $minRun . ',}/', $label, $m, PREG_OFFSET_CAPTURE) < 1) { continue; }
            foreach ($m[0] as [$run, $at]) {
                // Glued into the words of a name ("lami" + hash + "l"): a label that is a hash on its own, or one between
                // hyphens ("entry-3fa9c1b27d-1", a generated host), is another thing.
                $before = $at > 0 ? $label[$at - 1] : '';
                $after = $label[$at + strlen($run)] ?? '';
                if (preg_match('/[g-z]/', $before . $after) !== 1) { continue; }
                $digits = preg_match_all('/\d/', $run);
                $letters = strlen($run) - $digits;
                $switches = preg_match_all('/(?<=\d)[a-f]|(?<=[a-f])\d/', $run);
                if ($digits >= (int) ($h['min_digits'] ?? 3) && $letters >= (int) ($h['min_letters'] ?? 1) && $switches >= (int) ($h['min_switches'] ?? 2)) { return true; }
            }
        }
        return false;
    }

    /** Every language's entries of a list of the data file, folded. @return list<string> */
    private static function words(string $list): array
    {
        static $cache = [];
        if (isset($cache[$list])) { return $cache[$list]; }
        $out = [];
        foreach ((array) (self::data()[$list] ?? []) as $lang => $words) {
            if (str_starts_with((string) $lang, '_') || !is_array($words)) { continue; }
            foreach ($words as $w) { $out[] = self::fold((string) $w); }
        }
        return $cache[$list] = array_values(array_unique(array_filter($out, 'strlen')));
    }

    /** Lower case, accents off, one space between words. */
    private static function fold(string $s): string
    {
        return trim((string) preg_replace('/\s+/u', ' ', IdentityTokens::fold($s) !== '' ? self::lowerKeep($s) : mb_strtolower($s)));
    }

    /** Lower case and accents off, punctuation kept (a phrase's hyphen, a bracket around a word). */
    private static function lowerKeep(string $s): string
    {
        $s = mb_strtolower($s);
        if (class_exists(\Normalizer::class)) {
            $n = \Normalizer::normalize($s, \Normalizer::FORM_D);
            if (is_string($n)) { $s = (string) preg_replace('/\p{Mn}+/u', '', $n); }
        }
        return $s;
    }

    /** @return array<string, mixed> */
    private static function data(): array
    {
        return self::$data ??= (array) json_decode((string) @file_get_contents(dirname(__DIR__, 3) . '/Config/masked_values.json'), true);
    }
}

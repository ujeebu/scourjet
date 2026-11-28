<?php
namespace App\Lib\Harvester\Entity;

/**
 * The words the matcher reads by meaning (app/Config/match_vocabulary.json), folded like names.
 * A missing or unreadable file gives empty lists: the matcher then only reads spelling.
 */
final class MatchVocabulary
{
    /** @var array<string, array<string, true>>|null list name => folded word => true */
    private static ?array $lists = null;

    /**
     * Words that make an item a different thing from the item it names ("refurbished",
     * "compatible", "upgrade").
     *
     * @return array<string, true>
     */
    /** @var array<string, true>|null */
    private static ?array $placeholders = null;

    /** @var array<string, mixed>|null match_vocabulary.json, read once */
    private static ?array $vocab = null;

    /** @return array<string, mixed> */
    private static function vocab(): array
    {
        return self::$vocab ??= (array) json_decode((string) @file_get_contents(dirname(__DIR__, 3) . '/Config/match_vocabulary.json'), true);
    }

    /** An email whose mailbox is a role's, not a person's ("info@", "sales@", "contact@": match_vocabulary.json role_mailboxes). */
    public static function isRoleMailbox(string $email): bool
    {
        $at = strrpos($email, '@');
        $box = strtolower(trim($at === false ? $email : substr($email, 0, $at)));
        $box = (string) preg_replace('/[._+-]?\d+$/', '', $box);   // "info2", "sales-1"
        return $box !== '' && in_array($box, array_map('strtolower', (array) (self::vocab()['role_mailboxes'] ?? [])), true);
    }

    /**
     * A value that is only a measure ("65 inches", "164 cm", "1.5 kg"): its dimension and its amount in that dimension's
     * base unit (match_vocabulary.json measure_units), null when it is anything else or its unit is not listed.
     *
     * @return array{0: string, 1: float}|null
     */
    public static function measure(string $value): ?array
    {
        $units = (array) (self::vocab()['measure_units'] ?? []);
        $v = mb_strtolower(trim($value));
        if (preg_match('/^(\d+(?:[.,]\d+)?)\s*-?\s*(["″]|[\p{L}]+)\.?$/u', $v, $m) !== 1) { return null; }
        $unit = $m[2];
        if (!isset($units[$unit]) && isset($units[rtrim($unit, 's')])) { $unit = rtrim($unit, 's'); }
        if (!isset($units[$unit]) || !is_array($units[$unit])) { return null; }
        return [(string) $units[$unit][0], (float) str_replace(',', '.', $m[1]) * (float) $units[$unit][1]];
    }

    /** A value that holds the place of a missing one ("N/A", "unknown"): it names nothing (match_vocabulary.json placeholder_values). */
    public static function isPlaceholder(string $value): bool
    {
        if (self::$placeholders === null) {
            $j = json_decode((string) @file_get_contents(dirname(__DIR__, 3) . '/Config/match_vocabulary.json'), true);
            self::$placeholders = array_fill_keys(array_map(static fn($v): string => mb_strtolower(trim((string) $v)), (array) ($j['placeholder_values'] ?? [])), true);
        }
        return isset(self::$placeholders[mb_strtolower(trim($value))]);
    }

    public static function variantMarkers(): array
    {
        return self::lists()['variant_markers'] ?? [];
    }

    /**
     * Words and phrases after which a name refers to another item ("for", "compatible with",
     * "pour", "für"), each as its folded words.
     *
     * @return list<list<string>>
     */
    public static function referencePhrases(): array
    {
        if (self::$referencePhrases === null) {
            self::$referencePhrases = [];
            foreach ((array) (self::data()['reference_words'] ?? []) as $w) {
                $words = IdentityTokens::sequence((string) $w);
                if ($words !== []) { self::$referencePhrases[] = $words; }
            }
        }
        return self::$referencePhrases;
    }

    /** @var list<list<string>>|null */
    private static ?array $referencePhrases = null;

    /**
     * Words and phrases a name writes before the venue it is in ("at", "inside", "im", "presso": match_vocabulary.json
     * venue_linkers), each as its folded words, the longest first.
     *
     * @return list<list<string>>
     */
    public static function venueLinkers(): array
    {
        if (self::$venueLinkers === null) {
            self::$venueLinkers = [];
            foreach ((array) (self::data()['venue_linkers'] ?? []) as $w) {
                $words = IdentityTokens::sequence((string) $w);
                if ($words !== []) { self::$venueLinkers[] = $words; }
            }
            usort(self::$venueLinkers, static fn(array $a, array $b): int => count($b) <=> count($a));
        }
        return self::$venueLinkers;
    }

    /** @var list<list<string>>|null */
    private static ?array $venueLinkers = null;

    /**
     * A folded address word in the form addresses are compared in ("fourth" is "4th",
     * "boulevard" is "bd"); other words as they are.
     */
    public static function placeWord(string $token): string
    {
        if (self::$placeWords === null) {
            self::$placeWords = [];
            foreach ((array) (self::data()['place_words'] ?? []) as $canonical => $variants) {
                $c = implode('', IdentityTokens::sequence((string) $canonical));
                foreach ((array) $variants as $v) {
                    $f = implode('', IdentityTokens::sequence((string) $v));
                    if ($c !== '' && $f !== '') { self::$placeWords[$f] = $c; }
                }
            }
        }
        return self::$placeWords[$token] ?? $token;
    }

    /** place_words forms that name a street (not an ordinal, a compass point or a building part). */
    private const STREET_FORMS = ['st', 'rd', 'av', 'bd', 'dr', 'ln', 'pl', 'ct', 'sq', 'hwy', 'pkwy', 'rte', 'ch', 'imp', 'vle', 'cso', 'tv', 'lgo', 'cl', 'pso'];

    /** True for a folded word that names a street (a place_words street form, or a street_words word). */
    public static function isStreetWord(string $token): bool
    {
        return in_array(self::placeWord($token), self::STREET_FORMS, true) || isset(self::lists()['street_words'][$token]);
    }

    /**
     * True when a schema column, by its name, holds the place a person works at
     * (match_vocabulary.json `practice_fields`, compared as folded words).
     */
    public static function isPracticeField(string $name): bool
    {
        $folded = implode(' ', IdentityTokens::sequence(str_replace('_', ' ', $name)));
        foreach ((array) (self::data()['practice_fields'] ?? []) as $f) {
            if ($folded !== '' && $folded === implode(' ', IdentityTokens::sequence(str_replace('_', ' ', (string) $f)))) {
                return true;
            }
        }
        return false;
    }

    /** @var array<string, string>|null folded variant => canonical form */
    private static ?array $placeWords = null;
    private static ?array $data = null;

    private static function data(): array
    {
        if (self::$data === null) {
            $d = json_decode((string) @file_get_contents(dirname(__DIR__, 3) . '/Config/match_vocabulary.json'), true);
            self::$data = is_array($d) ? $d : [];
        }
        return self::$data;
    }

    /** @return array<string, array<string, true>> word lists (lists of strings) */
    private static function lists(): array
    {
        if (self::$lists === null) {
            self::$lists = [];
            foreach (self::data() as $name => $words) {
                if (!is_array($words) || !array_is_list($words) || str_starts_with((string) $name, '_') || in_array($name, ['reference_words', 'venue_linkers'], true)) { continue; }
                foreach ($words as $w) {
                    foreach (IdentityTokens::sequence((string) $w) as $t) { self::$lists[(string) $name][$t] = true; }
                }
            }
        }
        return self::$lists;
    }
}

<?php

declare(strict_types=1);

namespace App\Lib\Engine\DataApi;

/**
 * The three-letter codes a data API may write countries and languages in (app/Config/iso_codes.json, bin/build-iso-codes.php): a
 * country's ISO 3166-1 alpha-2 and alpha-3 codes (IE and IRL), a language's ISO 639-1 code and its ISO 639-2 codes (de, deu and
 * ger). Data only: no API is named here.
 */
final class IsoCodes
{
    /** @var array{countries: array<string, string>, languages: array<string, list<string>>, alpha2: array<string, string>, lang2: array<string, string>}|null */
    private static ?array $data = null;

    /** A country's alpha-3 code from its alpha-2 (IE: IRL); null when unknown. */
    public static function alpha3(string $alpha2): ?string
    {
        return self::data()['countries'][strtoupper(trim($alpha2))] ?? null;
    }

    /** A country's alpha-2 code from its alpha-3 (IRL: IE), or from its alpha-2 itself; null when unknown. */
    public static function alpha2(string $code): ?string
    {
        $c = strtoupper(trim($code));
        if (strlen($c) === 2) { return isset(self::data()['countries'][$c]) ? $c : null; }
        return self::data()['alpha2'][$c] ?? null;
    }

    /** A language's ISO 639-1 code from any of its codes (eng, ger, deu, en: en, de); null when it has none (mul, und). */
    public static function language(string $code): ?string
    {
        $c = strtolower(trim($code));
        if (strlen($c) === 2) { return isset(self::data()['languages'][$c]) ? $c : null; }
        return self::data()['lang2'][$c] ?? null;
    }

    /** @return array{countries: array<string, string>, languages: array<string, list<string>>, alpha2: array<string, string>, lang2: array<string, string>} */
    private static function data(): array
    {
        if (self::$data !== null) { return self::$data; }
        $d = json_decode((string) @file_get_contents(dirname(__DIR__, 3) . '/Config/iso_codes.json'), true);
        $countries = array_map('strval', (array) ($d['countries'] ?? []));
        $languages = array_map(static fn($l): array => array_values(array_map('strval', (array) $l)), (array) ($d['languages'] ?? []));
        $lang2 = [];
        foreach ($languages as $two => $codes) {
            foreach ($codes as $three) { $lang2[$three] = (string) $two; }
        }
        return self::$data = ['countries' => $countries, 'languages' => $languages, 'alpha2' => array_flip($countries), 'lang2' => $lang2];
    }
}

<?php

declare(strict_types=1);

namespace App\Lib\Engine\Contract;

use Giggsey\Locale\Locale;
use libphonenumber\PhoneNumberUtil;

/**
 * A contract's region: an ISO 3166 alpha-2 code, the hint national phone numbers are read with (R1, R8).
 * Both the codes and the country names come from data (libphonenumber's regions, giggsey/locale's names), never
 * from code (R10).
 */
final class Region
{
    /** @var array<string, true>|null */
    private static ?array $supported = null;

    /** @var array<string, list<array{0: string, 1: string}>> locale => [lower-case name, code] */
    private static array $names = [];

    /** Whether $code (any case) is a region the numbering data knows. */
    public static function valid(string $code): bool
    {
        if (self::$supported === null) {
            self::$supported = array_fill_keys(PhoneNumberUtil::getInstance()->getSupportedRegions(), true);
        }
        return isset(self::$supported[strtoupper(trim($code))]);
    }

    /** $code upper-cased when it is a known region, else ''. */
    public static function normal(string $code): string
    {
        $code = strtoupper(trim($code));
        return self::valid($code) ? $code : '';
    }

    /**
     * The one region whose country name the place names, in English or a contract language; '' when it names
     * none or more than one. A longer name wins over one inside it ("Papua New Guinea" is not also "Guinea").
     *
     * @param list<string> $languages
     */
    public static function fromPlace(string $place, array $languages = []): string
    {
        $hay = mb_strtolower(trim($place));
        if ($hay === '') {
            return '';
        }
        $hits = [];
        foreach (array_unique(['en', ...array_map(static fn ($l) => strtolower(trim((string) $l)), $languages)]) as $locale) {
            foreach (self::names($locale) as [$name, $code]) {
                if (preg_match_all('/(?<![\p{L}\p{N}])' . preg_quote($name, '/') . '(?![\p{L}\p{N}])/u', $hay, $m, PREG_OFFSET_CAPTURE)) {
                    foreach ($m[0] as [$text, $at]) {
                        $hits[] = [$at, $at + strlen($text), $code];
                    }
                }
            }
        }
        usort($hits, static fn (array $a, array $b): int => ($b[1] - $b[0]) <=> ($a[1] - $a[0]));
        $taken = [];
        $codes = [];
        foreach ($hits as [$from, $to, $code]) {
            foreach ($taken as [$f, $t]) {
                if ($from < $t && $f < $to && !($from === $f && $to === $t)) {
                    continue 2;
                }
            }
            $taken[] = [$from, $to];
            $codes[$code] = true;
        }
        return count($codes) === 1 ? (string) array_key_first($codes) : '';
    }

    /** @return list<array{0: string, 1: string}> */
    private static function names(string $locale): array
    {
        if (!isset(self::$names[$locale])) {
            $list = [];
            try {
                $all = in_array($locale, Locale::getSupportedLocales(), true) ? Locale::getAllCountriesForLocale($locale) : [];
            } catch (\Throwable) {
                $all = [];
            }
            foreach ($all as $code => $name) {
                if (self::valid((string) $code) && trim((string) $name) !== '') {
                    $list[] = [mb_strtolower(trim((string) $name)), strtoupper((string) $code)];
                }
            }
            self::$names[$locale] = $list;
        }
        return self::$names[$locale];
    }
}

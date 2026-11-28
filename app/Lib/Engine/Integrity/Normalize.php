<?php

declare(strict_types=1);

namespace App\Lib\Engine\Integrity;

use App\Lib\Engine\Contract\Region;
use libphonenumber\NumberParseException;
use libphonenumber\PhoneNumberFormat;
use libphonenumber\PhoneNumberUtil;

/**
 * One canonical form per value type, so two spellings of the same value compare equal.
 * Accents stay significant: NFKC folds compatibility forms, never diacritics.
 */
final class Normalize
{
    public const DIGITS = [
        '٠' => '0', '١' => '1', '٢' => '2', '٣' => '3', '٤' => '4',
        '٥' => '5', '٦' => '6', '٧' => '7', '٨' => '8', '٩' => '9',
        '۰' => '0', '۱' => '1', '۲' => '2', '۳' => '3', '۴' => '4',
        '۵' => '5', '۶' => '6', '۷' => '7', '۸' => '8', '۹' => '9',
    ];

    /** type is one of phone|url|email|text|number|date|name */
    public static function value(string $v, string $type): string
    {
        return match ($type) {
            'phone' => self::phone($v),
            'url' => self::url($v),
            'email' => mb_strtolower(trim($v)),
            default => self::text($v),
        };
    }

    /** Digits only (after NFKC, so fullwidth digits count), with Arabic-Indic and Eastern Arabic digits mapped to 0-9. */
    public static function phone(string $v): string
    {
        return (string) preg_replace('/\D+/', '', strtr(self::nfkc($v), self::DIGITS));
    }

    /**
     * The one phone rule of the engine: the number in E.164 (+ and digits), or null when it is not a valid number.
     * A number written with + is read as written; a national number needs the region it is national to (ISO 3166
     * alpha-2, the contract's): without one it names no country and gives null. Only the digits are read (after NFKC
     * and the digit mapping), so letters and extensions never turn into digits.
     */
    public static function e164(string $v, string $region = ''): ?string
    {
        $s = strtr(self::nfkc($v), self::DIGITS);
        $digits = (string) preg_replace('/\D+/', '', $s);
        if ($digits === '' || strlen($digits) > 17) {
            return null;
        }
        $international = preg_match('/^[\s(]*\+/u', $s) === 1;
        $region = Region::normal($region);
        if (!$international && $region === '') {
            return null;
        }
        $util = PhoneNumberUtil::getInstance();
        try {
            $n = $util->parse(($international ? '+' : '') . $digits, $international ? null : $region);
        } catch (NumberParseException) {
            return null;
        }
        return $util->isValidNumber($n) ? $util->format($n, PhoneNumberFormat::E164) : null;
    }

    /**
     * Whether two phones are the same line: their E.164 forms when both are valid numbers (national ones read in
     * $region), else their digit strings, which must then be equal and not empty. Never a suffix of the digits.
     */
    public static function samePhone(string $a, string $b, string $region = ''): bool
    {
        $ea = self::e164($a, $region);
        $eb = $ea === null ? null : self::e164($b, $region);
        if ($ea !== null && $eb !== null) {
            return $ea === $eb;
        }
        $da = self::phone($a);
        return $da !== '' && $da === self::phone($b);
    }

    public static function url(string $v): string
    {
        $u = trim($v);
        $u = (string) preg_replace('~^[a-z][a-z0-9+.\-]*://~i', '', $u);
        $u = explode('#', $u, 2)[0];
        [$base, $query] = array_pad(explode('?', $u, 2), 2, '');
        $slash = strpos($base, '/');
        $host = $slash === false ? $base : substr($base, 0, $slash);
        $path = $slash === false ? '' : substr($base, $slash);
        $host = (string) preg_replace('/^www\./', '', strtolower($host));
        $path = rtrim($path, '/');

        $kept = [];
        foreach ($query === '' ? [] : explode('&', $query) as $pair) {
            $key = strtolower(explode('=', $pair, 2)[0]);
            if ($pair === '' || str_starts_with($key, 'utm_') || $key === 'gclid' || $key === 'fbclid') {
                continue;
            }
            $kept[] = $pair;
        }
        return $host . $path . ($kept ? '?' . implode('&', $kept) : '');
    }

    public static function text(string $v): string
    {
        $s = self::nfkc($v);
        $s = function_exists('mb_convert_case') ? mb_convert_case($s, MB_CASE_FOLD) : mb_strtolower($s);
        return trim((string) preg_replace('/[\s\x{00A0}\x{202F}]+/u', ' ', $s));
    }

    /** NFKC (compatibility forms such as fullwidth digits folded), accents kept. */
    public static function nfkc(string $s): string
    {
        if (extension_loaded('intl')) {
            $n = \Normalizer::normalize($s, \Normalizer::FORM_KC);
            if ($n !== false) {
                return $n;
            }
        }
        return $s;
    }
}

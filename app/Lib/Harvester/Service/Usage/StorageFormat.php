<?php
namespace App\Lib\Harvester\Service\Usage;

use App\Lib\I18n\{Formats, Lang};

/**
 * Sizes and days as the Storage tab says them, in the page's language: "0 B", "512 B", "1.2 MB", "120 MB" (binary units, one
 * decimal under 10), and the short day the app's lists use ("3 Dec 2026", as a share link's "Expires 21 Nov 2026"). Neither
 * breaks across lines (no-break spaces).
 */
final class StorageFormat
{
    public static function size(int $bytes): string
    {
        $bytes = max(0, $bytes);
        if ($bytes < 1024) { return self::together(t('{n} B', ['n' => Formats::number($bytes)])); }
        $v = $bytes / 1024;
        $unit = 0;
        while ($v >= 1024 && $unit < 3) { $v /= 1024; $unit++; }
        $decimals = $v < 9.95 && round($v, 1) !== round($v) ? 1 : 0;
        $n = Formats::number(round($v, $decimals), $decimals);
        return self::together(match ($unit) {
            0 => t('{n} KB', ['n' => $n]),
            1 => t('{n} MB', ['n' => $n]),
            2 => t('{n} GB', ['n' => $n]),
            default => t('{n} TB', ['n' => $n]),
        });
    }

    private static function together(string $size): string
    {
        return str_replace(' ', "\u{00A0}", $size);
    }

    /** A unix time as its UTC day, short: "3 Dec 2026", "3 déc. 2026", "3 dic 2026". */
    public static function day(int $time): string
    {
        $lang = Lang::current();
        if ($lang === Lang::SOURCE || $lang === Lang::PSEUDO || !class_exists(\IntlDateFormatter::class)) {
            return self::together(gmdate('j M Y', $time));
        }
        $f = \IntlDateFormatter::create($lang, \IntlDateFormatter::MEDIUM, \IntlDateFormatter::NONE, 'UTC');
        $s = $f !== null ? $f->format($time) : false;
        return self::together(is_string($s) ? $s : gmdate('j M Y', $time));
    }
}

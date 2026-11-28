<?php
namespace App\Lib\Harvester\Language;

/**
 * Numbers as the search's languages write them (M5): digits of any script read as ASCII digits
 * (١٢٣, ۱۲۳, １２３, १२३), the Arabic decimal and group marks (٫ ٬) as a point and a comma, and a
 * written number whose one mark could be either a decimal or a thousands mark ("1.250", "1,250",
 * "12.500 €") read with the decimal mark of the search's languages (ValueLocale, ICU's data):
 * 1250 in French or German, 1.25 in English. When the search's languages disagree on it, the
 * value is ambiguous (ambiguous()): read as its first language writes it and flagged unverified
 * by the caller, never silently guessed.
 */
final class LocaleNumbers
{
    /** Digits of other scripts, to ASCII. */
    public static function ascii(string $s): string
    {
        if (preg_match('/[^\x00-\x7F]/', $s) !== 1) { return $s; }
        $s = strtr($s, ['٫' => '.', '٬' => ',', '，' => ',', '．' => '.']);
        return (string) preg_replace_callback('/\p{Nd}/u', static function (array $m): string {
            $c = \IntlChar::class;
            if (class_exists($c)) {
                $v = \IntlChar::charDigitValue($m[0]);
                return $v >= 0 && $v <= 9 ? (string) $v : $m[0];
            }
            return $m[0];
        }, $s);
    }

    /** True when a written number's only mark could be a decimal or a thousands mark: one '.' or ',' and exactly three digits after it. */
    public static function eitherMark(string $written): bool
    {
        $d = (string) preg_replace('/[\x{00A0}\x{202F} ]/u', '', $written);
        return preg_match('/^-?\d{1,3}[.,]\d{3}$/', $d) === 1;
    }

    /**
     * The decimal mark to read such a number with: the search's languages' when they agree, else
     * its first language's. English alone reads a point as before.
     */
    public static function decimalMark(): string
    {
        return ValueLocale::agreedDecimalMark() ?? ValueLocale::decimalMark(ValueLocale::languages()[0]);
    }

    /** True when the search's languages disagree on how to read a number written so ("1.250" in a search in French and English). */
    public static function ambiguous(string $written): bool
    {
        return self::eitherMark(self::ascii(trim($written))) && ValueLocale::agreedDecimalMark() === null;
    }

    /**
     * A number written in words in one of the search's languages ("deux millions", "dos millones",
     * "trois cent mille"), read with ICU's spell-out rules: the first run of words that ICU reads
     * whole, longest first, of two words or more unless the value is one word. A run ICU reads
     * only in part is no number, and neither is a lone word among others (never a part read as the
     * whole: "zwei Millionen" is not 2). Null when none; English is read by its own words first
     * (Validators\ValueCleaner).
     */
    public static function spelled(string $value): ?float
    {
        if (!class_exists(\NumberFormatter::class)) { return null; }
        $words = preg_split('/[^\p{L}-]+/u', mb_strtolower(trim($value)), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        if ($words === [] || count($words) > 12) { return null; }
        foreach (ValueLocale::languages() as $lang) {
            $f = new \NumberFormatter($lang, \NumberFormatter::SPELLOUT);
            for ($i = 0; $i < count($words); $i++) {
                for ($j = count($words); $j > $i; $j--) {
                    $phrase = implode(' ', array_slice($words, $i, $j - $i));
                    $pos = 0;
                    $n = $f->parse($phrase, \NumberFormatter::TYPE_DOUBLE, $pos);
                    // One word next to others may be the start of a number ICU reads only in part ("zwei Millionen"): never taken.
                    if ($j - $i < 2 && count($words) > 1) { continue; }
                    if ($n !== false && $pos === strlen($phrase) && is_finite((float) $n) && (float) $n > 0) { return (float) $n; }
                }
            }
        }
        return null;
    }
}

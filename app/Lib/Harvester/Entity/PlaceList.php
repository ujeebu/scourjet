<?php
namespace App\Lib\Harvester\Entity;

/**
 * A place value that names several places, not one: a brand's branches summed up in one address ("Saldanha, Av. República,
 * and Parque das Nações", read off a page that lists them). It is no place of a row: it never agrees with an address nor
 * tells two apart (Normalizer::localityTokens), and its row is flagged for the person's check (FLAG, Service\RowChecks).
 *
 * A value names several places when it lists three or more parts (commas, semicolons, "&" or an "and" word: the countries'
 * location_words `and`, in the languages they list), one of them joined by "&" or an "and" word, and holds no digit: no
 * house number and no postcode, which an address of one place writes. "Tower Bridge Business, Drummond Rd, London SE16 4DG"
 * and "Rua Garrett 12 e 14" are one place; "Kreuzberg, Mitte and Neukölln" is three.
 */
final class PlaceList
{
    /** The flag a value naming several places carries in its field sources (Service\RowChecks: the row is partly confirmed). */
    public const FLAG = 'several_places';

    /** @var ?array<string, true> */
    private static ?array $and = null;

    public static function severalPlaces(string $value): bool
    {
        $v = trim($value);
        if ($v === '' || preg_match('/\d/', $v) === 1) { return false; }
        $parts = 0;
        $joined = false;
        foreach (preg_split('/\s*[,;]\s*/u', $v) ?: [] as $piece) {
            foreach (preg_split('/\s*&\s*/u', $piece) ?: [] as $j => $chunk) {
                if ($j > 0) { $joined = true; }
                // An "and" word between words: the chunk's parts on each side of it (a leading one, "and Parque...", joins the list).
                $words = IdentityTokens::sequence($chunk);
                $current = 0;
                foreach ($words as $w) {
                    if (isset(self::andWords()[$w])) { $joined = true; if ($current > 0) { $parts++; } $current = 0; continue; }
                    $current++;
                }
                if ($current > 0) { $parts++; }
            }
        }
        return $joined && $parts >= 3;
    }

    /** @return array<string, true> the "and" words of app/Config/countries.json's location_words, folded */
    private static function andWords(): array
    {
        if (self::$and === null) {
            $data = json_decode((string) @file_get_contents(dirname(__DIR__, 3) . '/Config/countries.json'), true);
            self::$and = [];
            foreach ((array) ($data['location_words']['and'] ?? []) as $w) {
                foreach (IdentityTokens::sequence((string) $w) as $t) { self::$and[$t] = true; }
            }
        }
        return self::$and;
    }
}

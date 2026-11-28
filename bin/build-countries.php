<?php
/**
 * Builds app/Config/countries.json, the country and region vocabulary location relevance reads
 * (Entity\Countries): every ISO 3166-1 country with its names in the main languages, folded the
 * way IdentityTokens folds text, and its country-code top-level domains; the UN M49 regions
 * (continents and their parts) with their names and member countries.
 *
 * Sources, all local: the ISO 3166-1 list of the iso-codes package
 * (/usr/share/iso-codes/json/iso_3166-1.json) and the ICU data behind PHP intl (display names,
 * territory containment). Aliases and the word lists below are kept in the output as they are.
 *
 * Usage: php bin/build-countries.php [--iso=PATH] [--out=PATH]
 */

use App\Lib\Harvester\Entity\IdentityTokens;

require __DIR__ . '/../vendor/autoload.php';

$opts = getopt('', ['iso:', 'out:', 'help']);
if (isset($opts['help'])) {
    fwrite(STDOUT, "Usage: php bin/build-countries.php [--iso=PATH] [--out=PATH]\n");
    exit(0);
}
$isoPath = (string) ($opts['iso'] ?? '/usr/share/iso-codes/json/iso_3166-1.json');
$out = (string) ($opts['out'] ?? __DIR__ . '/../app/Config/countries.json');
if (!extension_loaded('intl')) {
    fwrite(STDERR, "PHP intl is required\n");
    exit(1);
}
$iso = json_decode((string) @file_get_contents($isoPath), true);
if (!is_array($iso) || !is_array($iso['3166-1'] ?? null)) {
    fwrite(STDERR, "Cannot read the ISO 3166-1 list at $isoPath\n");
    exit(1);
}

/**
 * Languages whose display names are kept: the languages searches read pages and maps in. Catalan is one (a search in
 * Barcelona reads Maps in it: "..., 08003 Barcelona, Espanya").
 */
$languages = ['en', 'fr', 'es', 'ca', 'de', 'it', 'pt', 'nl', 'ar', 'tr', 'ru'];

/** Other names a country goes by in text (abbreviations, former and short names). */
$aliases = [
    'US' => ['usa', 'u s a', 'united states of america'],
    'GB' => ['uk', 'u k', 'great britain', 'england', 'scotland', 'wales', 'northern ireland'],
    // In Arabic, the short names pages and maps write besides ICU's ("الدنمارك" beside "الدانمرك").
    'AE' => ['uae', 'u a e', 'الإمارات'],
    'SA' => ['السعودية'],
    'DK' => ['الدنمارك'],
    'TR' => ['turkey', 'turkiye'],
    'CZ' => ['czech republic'],
    'MK' => ['macedonia'],
    'SZ' => ['swaziland'],
    'CV' => ['cape verde'],
    'CI' => ['ivory coast'],
    'KR' => ['south korea'],
    'KP' => ['north korea'],
    'RU' => ['russia'],
    'NL' => ['holland'],
];

/** Country-code domains used as generic ones: never a country's evidence. */
$genericTlds = ['ac', 'ad', 'ai', 'am', 'as', 'bz', 'cc', 'cd', 'co', 'fm', 'gg', 'io', 'la', 'ly', 'me', 'ms', 'mu', 'nu', 'sh', 'so', 'st', 'tk', 'to', 'tv', 'vc', 'ws'];

/**
 * Names that are as often another place or a person's name (a US state, a given name): found in
 * text they only ever confirm the search's own country, never another one.
 */
$ambiguous = ['georgia', 'jersey', 'jordan', 'chad'];

/** A name right after one of these words is another place (New Mexico, New Jersey). */
$notAfter = ['new', 'nouvelle', 'nouveau', 'nueva', 'nuevo', 'novo', 'nova'];

$fold = static fn(string $s): string => implode(' ', IdentityTokens::sequence($s));

$countries = [];
foreach ($iso['3166-1'] as $c) {
    $code = strtoupper((string) ($c['alpha_2'] ?? ''));
    if (preg_match('/^[A-Z]{2}$/', $code) !== 1) { continue; }
    $names = [];
    // A name shorter than $min letters is too often a word of its own (an alias may be shorter).
    $add = static function (string $name, int $min = 4) use (&$names, $fold): void {
        foreach (array_merge([$name], preg_match('/^(.*)\((.*)\)\s*$/u', $name, $m) === 1 ? [$m[1], $m[2]] : []) as $n) {
            $f = $fold($n);
            // Short Latin words collide with other words; other scripts write a name in fewer letters.
            $least = preg_match('/\p{Latin}/u', $f) === 1 ? $min : min($min, 3);
            if ($f !== '' && mb_strlen(str_replace(' ', '', $f)) >= $least) { $names[$f] = true; }
        }
    };
    foreach (['name', 'common_name'] as $k) {
        $n = (string) ($c[$k] ?? '');
        if ($n !== '' && !str_contains($n, ',')) { $add($n); }
    }
    foreach ($languages as $lang) {
        $n = (string) \Locale::getDisplayRegion('-' . $code, $lang);
        if ($n !== '' && $n !== $code) { $add($n); }
    }
    foreach ($aliases[$code] ?? [] as $a) { $add($a, 2); }
    $tlds = [strtolower($code)];
    if ($code === 'GB') { $tlds[] = 'uk'; }
    $countries[$code] = ['names' => array_keys($names), 'tlds' => array_values(array_diff($tlds, $genericTlds))];
}
ksort($countries);

// A name several countries share (a territory named after its country) is kept only for the
// country it is the English name of, else dropped: it names no one country.
$owners = [];
foreach ($countries as $code => $c) {
    foreach ($c['names'] as $n) { $owners[$n][] = $code; }
}
foreach ($owners as $n => $codes) {
    if (count($codes) < 2) { continue; }
    foreach ($codes as $code) {
        if ($fold((string) \Locale::getDisplayRegion('-' . $code, 'en')) !== $n) {
            $countries[$code]['names'] = array_values(array_diff($countries[$code]['names'], [$n]));
        }
    }
}

// UN M49 regions from ICU territory containment: the world's continents and their parts.
$containment = \ResourceBundle::create('supplementalData', 'ICUDATA', false)['territoryContainment'] ?? null;
$members = static function (string $code) use (&$members, $containment, $countries): array {
    $out = [];
    $kids = $containment[$code] ?? null;
    if ($kids === null) { return isset($countries[$code]) ? [$code] : []; }
    foreach ($kids as $k) { array_push($out, ...$members((string) $k)); }
    return $out;
};
/**
 * Groupings ICU names without listing their members: the European Union (member states, 2026).
 * A region's code is also how a search location may name it ("EU").
 */
$groupings = ['EU' => ['AT', 'BE', 'BG', 'CY', 'CZ', 'DE', 'DK', 'EE', 'ES', 'FI', 'FR', 'GR', 'HR', 'HU', 'IE', 'IT', 'LT', 'LU', 'LV', 'MT', 'NL', 'PL', 'PT', 'RO', 'SE', 'SI', 'SK']];

/**
 * Countries a continent's everyday name also covers though M49 places them in another region:
 * the transcontinental countries (and Cyprus, an EU member in Western Asia). Kept in the output
 * as data, applied when the vocabulary is read.
 */
$transcontinental = ['150' => ['AM', 'AZ', 'CY', 'GE', 'KZ', 'TR'], '142' => ['EG', 'RU']];

/**
 * National numbering plans shared by regions with a phone code of their own, one group per plan: any member dials
 * the others' numbers as national numbers, so a number of one, written nationally, is read in a search of any other
 * (Validators\PhoneValidator). France with its overseas departments and collectivities.
 */
$nationalDialling = [['FR', 'GP', 'MQ', 'GF', 'RE', 'YT', 'PM', 'BL', 'MF']];

/** Two-letter forms in use that are not the ISO code (UK for GB, EL for GR in EU usage). */
$codeAliases = ['UK' => 'GB', 'EL' => 'GR'];

/**
 * Words before a place name that make it where the search looks ("operating in Morocco", "based in
 * the US", "en France"), in the vocabulary's languages; `linkers` may stand between such a word and
 * the name, `and` words continue a list of places.
 */
$locationWords = [
    'before' => ['in', 'inside', 'within', 'across', 'throughout', 'near', 'around', 'en', 'au', 'aux', 'a', 'dans', 'em', 'no', 'na', 'nos', 'nas', 'im', 'nel', 'nella', 'nei', 'nelle', 'op', 'في', 'в', 'во'],
    'linkers' => ['the', 'la', 'le', 'l', 'les', 'el', 'los', 'las', 'der', 'die', 'das', 'dem', 'den', 'het', 'o', 'os'],
    'and' => ['and', 'or', 'et', 'ou', 'y', 'o', 'e', 'und', 'oder', 'en', 've', 'veya', 'و', 'او', 'и', 'или'],
    // Right before the location word, these make the place one the search is not about
    // ("not in", "except in", "trained in", "born in"): it never sets nor widens the location.
    'not_before' => ['not', 'except', 'excluding', 'outside', 'trained', 'studied', 'educated', 'born', 'graduated', 'qualified', 'raised', 'besides', 'unlike',
        'pas', 'sauf', 'hors', 'excepté', 'formé', 'formée', 'formés', 'formées', 'diplômé', 'diplômée', 'né', 'née', 'étudié',
        'no', 'excepto', 'salvo', 'formado', 'formada', 'nacido', 'nacida', 'estudió',
        'não', 'exceto', 'nascido', 'nascida',
        'nicht', 'außer', 'ausgenommen', 'ausgebildet', 'geboren', 'studiert',
        'non', 'tranne', 'eccetto', 'formato', 'nato', 'nata',
        'niet', 'behalve', 'opgeleid',
        'ليس', 'غير', 'باستثناء', 'عدا', 'خارج',
        'не', 'кроме'],
    // A negated scope ends at a clause break: punctuation, or one of these words.
    'clause_breaks' => ['but', 'however', 'whereas', 'mais', 'cependant', 'pero', 'porém', 'aber', 'jedoch', 'tuttavia', 'però', 'maar', 'لكن', 'но'],
];

$regions = [];
foreach (['002', '015', '202', '011', '014', '017', '018', '019', '419', '021', '005', '013', '029', '142', '030', '034', '035', '143', '145', '150', '039', '151', '154', '155', '009', '053', '054', '057', '061', 'EU'] as $code) {
    $list = array_values(array_unique(array_merge($members($code), $groupings[$code] ?? [])));
    sort($list);
    if ($list === []) { continue; }
    $names = [];
    foreach ($languages as $lang) {
        $f = $fold((string) \Locale::getDisplayRegion('-' . $code, $lang));
        if ($f !== '' && mb_strlen($f) >= 3 && !ctype_digit(str_replace(' ', '', $f))) { $names[$f] = true; }
    }
    $regions[$code] = ['names' => array_keys($names), 'countries' => $list];
}

$data = [
    'about' => 'Built by bin/build-countries.php from the ISO 3166-1 list (iso-codes) and ICU data. Names are folded like IdentityTokens.',
    'generic_tlds' => $genericTlds,
    'ambiguous' => $ambiguous,
    'not_after' => $notAfter,
    'code_aliases' => $codeAliases,
    'location_words' => $locationWords,
    'transcontinental' => $transcontinental,
    'national_dialling' => $nationalDialling,
    'countries' => $countries,
    'regions' => $regions,
];
file_put_contents($out, json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT) . "\n");
fwrite(STDOUT, sprintf("%d countries, %d regions -> %s\n", count($countries), count($regions), $out));

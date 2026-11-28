<?php
/**
 * Builds the `countries` part of app/Config/country_languages.json, what a place that is a group of countries reads
 * (Entity\CountryGroups): every country's population and its main languages, each with the share of its people who
 * write it, the most written first. A main language is one with official or de facto official status there; a country
 * with none takes its most written language. A share is the writing share where the data has one (Swiss German, spoken
 * by most and written by few), else the population share. Languages by their primary code ("sd_Deva": "sd").
 *
 * Source, local: ICU's territory data behind PHP intl (CLDR's territoryInfo: population, languages with their status and
 * shares). The file's other parts (`groups`, `group_words`, `no_place`) are kept as they are: they are edited by hand.
 *
 * Usage: php bin/build-country-languages.php [--out=PATH]
 */

require __DIR__ . '/../vendor/autoload.php';

$opts = getopt('', ['out:', 'help']);
if (isset($opts['help'])) {
    fwrite(STDOUT, "Usage: php bin/build-country-languages.php [--out=PATH]\n");
    exit(0);
}
$out = (string) ($opts['out'] ?? __DIR__ . '/../app/Config/country_languages.json');
if (!extension_loaded('intl')) {
    fwrite(STDERR, "PHP intl is required\n");
    exit(1);
}
$countries = json_decode((string) @file_get_contents(__DIR__ . '/../app/Config/countries.json'), true);
if (!is_array($countries['countries'] ?? null)) {
    fwrite(STDERR, "Cannot read app/Config/countries.json\n");
    exit(1);
}
$info = \ResourceBundle::create('supplementalData', 'ICUDATA', false)['territoryInfo'] ?? null;
if ($info === null) {
    fwrite(STDERR, "ICU's territory data is not available\n");
    exit(1);
}

/**
 * A number as ICU's resource data encodes it (CLDR's populations and shares): the millions are the exponent plus 50,
 * the rest the mantissa's digits after its first (57801597: 8.01597e7).
 */
$decode = static function (mixed $n): float {
    $n = (int) $n;
    if ($n <= 0) { return 0.0; }
    return (($n % 1000000) / 100000) * 10 ** (intdiv($n, 1000000) - 50);
};

$built = [];
foreach (array_keys($countries['countries']) as $code) {
    $row = $info[$code] ?? null;
    if ($row === null) { continue; }
    $figures = [];
    foreach ($row['territoryF'] ?? [] as $v) { $figures[] = $v; }
    $population = (int) round($decode($figures[2] ?? 0));
    $main = [];
    $all = [];
    foreach ($row as $lang => $l) {
        if ($lang === 'territoryF' || !$l instanceof \ResourceBundle) { continue; }
        $code2 = strtolower((string) preg_replace('/[_-].*$/', '', (string) $lang));
        if (preg_match('/^[a-z]{2,3}$/', $code2) !== 1) { continue; }
        $share = $decode($l['writingShareF'] ?? $l['populationShareF'] ?? 0);
        $all[$code2] = max($all[$code2] ?? 0.0, $share);
        if (in_array((string) ($l['officialStatus'] ?? ''), ['official', 'de_facto_official'], true)) { $main[$code2] = max($main[$code2] ?? 0.0, $share); }
    }
    if ($main === [] && $all !== []) {
        arsort($all);
        $main = [array_key_first($all) => reset($all)];
    }
    // A written form of another main language there is that language ("Norwegian Bokmål" and "Norwegian Nynorsk" are
    // Norwegian): ICU's English names tell, one name starting with the other's.
    foreach (array_keys($main) as $variety) {
        $name = mb_strtolower((string) \Locale::getDisplayLanguage($variety, 'en'));
        foreach (array_keys($main) as $lang) {
            $base = mb_strtolower((string) \Locale::getDisplayLanguage($lang, 'en'));
            if ($lang !== $variety && $base !== '' && isset($main[$variety]) && str_starts_with($name, $base . ' ')) {
                $main[$lang] = max($main[$lang], $main[$variety]);
                unset($main[$variety]);
            }
        }
    }
    arsort($main);
    $built[(string) $code] = ['population' => $population, 'languages' => array_map(static fn(float $s): float => round($s, 3), $main)];
}
ksort($built);

$kept = json_decode((string) @file_get_contents($out), true);
$kept = is_array($kept) ? $kept : [];
$data = [
    'about' => (string) ($kept['about'] ?? 'Countries as groups and their languages (Entity\\CountryGroups). `countries` is built by bin/build-country-languages.php from ICU\'s territory data (CLDR): each country\'s population and its main languages (official or de facto official) with the share of its people who write each. `groups`, `group_words` and `no_place` are edited by hand.'),
    'groups' => (array) ($kept['groups'] ?? []),
    'group_words' => (array) ($kept['group_words'] ?? []),
    'no_place' => (array) ($kept['no_place'] ?? []),
    'countries' => $built,
];
file_put_contents($out, json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT) . "\n");
fwrite(STDOUT, sprintf("%d countries -> %s\n", count($built), $out));

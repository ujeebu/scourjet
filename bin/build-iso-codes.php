<?php
/**
 * Builds app/Config/iso_codes.json, the three-letter codes a data API may write countries and languages in (Engine\DataApi\IsoCodes:
 * TED writes a buyer's country "IRL" and a title's language "eng"): every ISO 3166-1 country's alpha-2 code with its alpha-3, and
 * every ISO 639-2 language that has an ISO 639-1 code with its terminology and bibliographic codes (deu and ger for de).
 *
 * Sources, all local: the iso-codes package (/usr/share/iso-codes/json/iso_3166-1.json and iso_639-2.json).
 *
 * Usage: php bin/build-iso-codes.php [--iso-dir=PATH] [--out=PATH]
 */

$opts = getopt('', ['iso-dir:', 'out:', 'help']);
if (isset($opts['help'])) {
    fwrite(STDOUT, "Usage: php bin/build-iso-codes.php [--iso-dir=PATH] [--out=PATH]\n");
    exit(0);
}
$dir = rtrim((string) ($opts['iso-dir'] ?? '/usr/share/iso-codes/json'), '/');
$out = (string) ($opts['out'] ?? __DIR__ . '/../app/Config/iso_codes.json');
$countries = json_decode((string) @file_get_contents($dir . '/iso_3166-1.json'), true)['3166-1'] ?? null;
$languages = json_decode((string) @file_get_contents($dir . '/iso_639-2.json'), true)['639-2'] ?? null;
if (!is_array($countries) || !is_array($languages)) {
    fwrite(STDERR, "Cannot read the ISO 3166-1 and 639-2 lists in $dir\n");
    exit(1);
}
$c = [];
foreach ($countries as $x) {
    if (is_string($x['alpha_2'] ?? null) && is_string($x['alpha_3'] ?? null)) { $c[strtoupper($x['alpha_2'])] = strtoupper($x['alpha_3']); }
}
ksort($c);
$l = [];
foreach ($languages as $x) {
    if (!is_string($x['alpha_2'] ?? null) || !is_string($x['alpha_3'] ?? null)) { continue; }
    $codes = [strtolower($x['alpha_3'])];
    if (is_string($x['bibliographic'] ?? null) && strtolower($x['bibliographic']) !== $codes[0]) { $codes[] = strtolower($x['bibliographic']); }
    $l[strtolower($x['alpha_2'])] = $codes;
}
ksort($l);
$data = [
    'about' => 'Built by bin/build-iso-codes.php from the iso-codes package (ISO 3166-1 and ISO 639-2). countries: alpha-2 => alpha-3; languages: ISO 639-1 => its ISO 639-2 codes, the terminology code first, then the bibliographic one when it differs.',
    'countries' => $c,
    'languages' => $l,
];
file_put_contents($out, json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n");
fwrite(STDOUT, sprintf("%d countries, %d languages written to %s\n", count($c), count($l), $out));

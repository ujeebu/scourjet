<?php
/**
 * The public pages' catalogs against the English they translate (App\Lib\I18n\CatalogCheck): for each language, how many
 * English strings the pages use, how many are translated, then each one missing (shown in English until translated), each
 * stale translation (its English changed or went: translate the new English, delete the old entry) and each rule broken
 * (placeholders, tags, plural branches, dashes, exclamation marks, French spacing, Spanish ¿).
 *
 *   php bin/l10n-check.php [fr|es ...]
 *
 * Exit 0 when every catalog is complete and clean, 1 otherwise. The catalog tests (test/I18n/CatalogTest.php) run the same.
 */
require __DIR__ . '/../vendor/autoload.php';

$root = dirname(__DIR__);
$langs = array_slice($argv, 1) ?: \App\Lib\I18n\CatalogCheck::LANGS;
$check = new \App\Lib\I18n\CatalogCheck($root);
$total = count($check->sources());
$bad = 0;
foreach ($langs as $lang) {
    if (!in_array($lang, \App\Lib\I18n\CatalogCheck::LANGS, true)) { fwrite(STDERR, "no catalog for $lang\n"); $bad++; continue; }
    $report = $check->report($lang);
    $translated = $total - count($check->missing($lang));
    echo "$lang: $translated of $total strings translated, " . count($check->stale($lang)) . ' stale, '
        . count($check->problems($lang)) . " problems\n";
    foreach ($report as $line) { echo '  ' . $line . "\n"; }
    $bad += count($report);
}
exit($bad === 0 ? 0 : 1);

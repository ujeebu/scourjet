<?php
/**
 * A page for reviewing the public pages' translations in one place: every English string the pages use, with its French
 * and Spanish side by side, grouped by page, each plural shown for a few counts, and what is missing marked. Written to
 * the file given (one self-contained HTML file, no outside resource).
 *
 *   php bin/l10n-review.php <out.html>
 */
require __DIR__ . '/../vendor/autoload.php';

use App\Lib\I18n\{CatalogCheck, Lang, Typography};
use Taphra\L10n;

$out = $argv[1] ?? '';
if ($out === '') { fwrite(STDERR, "usage: php bin/l10n-review.php <out.html>\n"); exit(1); }
$root = dirname(__DIR__);
$check = new CatalogCheck($root);
$catalogs = ['fr' => $check->catalog('fr'), 'es' => $check->catalog('es')];

/** The page a string belongs to, from where it is used: shared when a layout, an element or a copy class uses it. */
$pageOf = static function (array $where): string {
    foreach ($where as $w) {
        if (preg_match('#^app/(Layouts|Elements|Lib/I18n)/#', $w)) { return 'Shared: header, footer, page shells'; }
    }
    $w = $where[0] ?? '';
    return match (true) {
        str_contains($w, 'home/landing') || str_contains($w, 'HomeController') => 'Home (landing page)',
        str_contains($w, 'home/why') || str_contains($w, 'WhyPage') || str_contains($w, 'landing.json') => 'Why ScourJet',
        str_contains($w, 'examples/') || str_contains($w, 'share/') || str_contains($w, 'ExamplesController') => 'Examples',
        str_contains($w, 'policy') => 'Usage policy',
        default => 'Sign in, sign-up and the waitlist',
    };
};
$order = ['Shared: header, footer, page shells', 'Home (landing page)', 'Why ScourJet', 'Examples', 'Usage policy', 'Sign in, sign-up and the waitlist'];
$groups = array_fill_keys($order, []);
foreach ($check->sources() as $key => $s) { $groups[$pageOf($s['where'])][$key] = $s; }

$h = static fn(string $v): string => htmlspecialchars($v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
/** A message with its {placeholders} and <tags> set apart. */
$show = static function (string $m) use ($h): string {
    $m = $h($m);
    $m = (string) preg_replace('/&lt;\/?[a-z][a-z0-9_]*&gt;/i', '<span class="tag">$0</span>', $m);
    return (string) preg_replace('/\{[^{}]*\}/', '<span class="ph">$0</span>', $m);
};
/** A plural message formatted for a few counts (other values left as their names). @return list<string> */
$samples = static function (string $message, string $lang): array {
    $plurals = L10n::pluralBranches($message);
    if ($plurals === []) { return []; }
    $out = [];
    foreach ([1, 3, 1500] as $n) {
        $args = [];
        foreach (L10n::placeholders($message) as $p) { $args[$p] = isset($plurals[$p]) ? $n : '{' . $p . '}'; }
        $out[] = L10n::format(Typography::apply($message, $lang), $args, $lang);
    }
    return $out;
};

$total = count($check->sources());
$counts = [];
foreach (['fr', 'es'] as $l) { $counts[$l] = $total - count($check->missing($l)); }
ob_start();
?><!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>ScourJet translations review</title>
<style>
:root { --bg: #f8f8f6; --paper: #fff; --ink: #18191b; --ink2: #55565c; --muted: #8a8b90; --line: #e4e4e0; --ph: #7a3fb0; --ph-bg: #f3ecfa; --tag: #1f6f5c; --miss: #b3261e; --miss-bg: #fdecea; }
@media (prefers-color-scheme: dark) { :root { --bg: #111214; --paper: #1a1b1e; --ink: #ececee; --ink2: #c3c5ca; --muted: #8d8f96; --line: #2c2d31; --ph: #c9a2f0; --ph-bg: #2a2233; --tag: #7fd3bd; --miss: #ff8a80; --miss-bg: #3a1d1b; } }
* { box-sizing: border-box; }
body { margin: 0; background: var(--bg); color: var(--ink); font: 14px/1.5 -apple-system, "Segoe UI", Roboto, system-ui, sans-serif; }
header { padding: 24px 24px 8px; max-width: 1400px; margin: 0 auto; }
h1 { margin: 0 0 6px; font-size: 22px; }
.lead { margin: 0 0 4px; color: var(--ink2); max-width: 900px; }
.tools { position: sticky; top: 0; z-index: 2; background: var(--bg); padding: 10px 24px; max-width: 1400px; margin: 0 auto; display: flex; gap: 16px; align-items: center; flex-wrap: wrap; border-bottom: 1px solid var(--line); }
.tools input { flex: 1 1 260px; max-width: 420px; padding: 7px 10px; border: 1px solid var(--line); border-radius: 8px; background: var(--paper); color: var(--ink); font: inherit; }
.tools nav { display: flex; gap: 12px; flex-wrap: wrap; font-size: 13px; }
.tools a { color: var(--ink2); }
main { max-width: 1400px; margin: 0 auto; padding: 8px 24px 48px; }
h2 { margin: 28px 0 10px; font-size: 17px; }
h2 small { color: var(--muted); font-weight: 400; font-size: 13px; }
table { width: 100%; border-collapse: collapse; background: var(--paper); border: 1px solid var(--line); border-radius: 10px; overflow: hidden; table-layout: fixed; }
th, td { text-align: left; vertical-align: top; padding: 10px 12px; border-top: 1px solid var(--line); overflow-wrap: anywhere; }
thead th { border-top: 0; font-size: 12px; color: var(--muted); font-weight: 600; background: var(--paper); }
td .meta { display: block; margin-top: 4px; color: var(--muted); font-size: 11.5px; }
.ph { color: var(--ph); background: var(--ph-bg); border-radius: 4px; padding: 0 2px; font-family: ui-monospace, Menlo, monospace; font-size: 12.5px; }
.tag { color: var(--tag); font-family: ui-monospace, Menlo, monospace; font-size: 12px; }
.ctx { display: inline-block; margin-bottom: 4px; padding: 0 6px; border: 1px solid var(--line); border-radius: 10px; font-size: 11px; color: var(--ink2); }
.samples { margin: 6px 0 0; padding-left: 16px; color: var(--ink2); font-size: 12.5px; }
.missing { color: var(--miss); background: var(--miss-bg); }
@media (max-width: 760px) {
  header, .tools, main { padding-left: 16px; padding-right: 16px; }
  table, thead, tbody, tr, th, td { display: block; }
  thead { display: none; }
  tr { border-top: 1px solid var(--line); padding: 6px 0; }
  td { border: 0; padding: 4px 12px; }
  td::before { content: attr(data-l); display: block; font-size: 11px; color: var(--muted); font-weight: 600; }
}
</style>
</head>
<body>
<header>
  <h1>ScourJet public pages: English, French, Spanish</h1>
  <p class="lead"><?= $total ?> strings. French: <?= $counts['fr'] ?> translated. Spanish: <?= $counts['es'] ?> translated. Generated <?= gmdate('j F Y, H:i') ?> UTC from app/Translations (fr.yml, es.yml) and the English in the code; the words are in app/Translations/glossary.md.</p>
  <p class="lead">Placeholders like <span class="ph">{name}</span> are filled in on the page; <span class="tag">&lt;tag&gt;</span> pairs are links. French no-break spaces before : ; ? are added on the page. Plurals show what a page says for 1, 3 and 1,500.</p>
</header>
<div class="tools">
  <input type="search" placeholder="Filter: any word in any language" aria-label="Filter the strings" id="q">
  <nav aria-label="Pages"><?php foreach ($order as $i => $g): if ($groups[$g] === []) { continue; } ?><a href="#g<?= $i ?>"><?= $h($g) ?></a><?php endforeach ?></nav>
</div>
<main>
<?php foreach ($order as $i => $g): if ($groups[$g] === []) { continue; } ?>
  <section id="g<?= $i ?>">
    <h2><?= $h($g) ?> <small><?= count($groups[$g]) ?> strings</small></h2>
    <table>
      <colgroup><col style="width:34%"><col style="width:33%"><col style="width:33%"></colgroup>
      <thead><tr><th scope="col">English (the source)</th><th scope="col">Français</th><th scope="col">Español</th></tr></thead>
      <tbody>
      <?php foreach ($groups[$g] as $key => $s): ?>
        <tr>
          <td data-l="English" lang="en"><?php if ($s['context'] !== null): ?><span class="ctx">meaning: <?= $h($s['context']) ?></span><br><?php endif ?><?= $show($s['source']) ?>
            <?php if (($ex = $samples($s['source'], 'en')) !== []): ?><ul class="samples"><?php foreach ($ex as $e): ?><li><?= $h($e) ?></li><?php endforeach ?></ul><?php endif ?>
            <span class="meta"><?= $h(implode(', ', array_slice($s['where'], 0, 3)) . (count($s['where']) > 3 ? ' and ' . (count($s['where']) - 3) . ' more' : '')) ?></span></td>
          <?php foreach (['fr', 'es'] as $l): $t = $catalogs[$l][$key] ?? null; ?>
          <td data-l="<?= $h(Lang::NAMES[$l]) ?>" lang="<?= $l ?>"<?= $t === null ? ' class="missing"' : '' ?>><?php if ($t === null): ?>Not translated: the page shows the English.<?php else: ?><?= $show($t) ?>
            <?php if (($ex = $samples($t, $l)) !== []): ?><ul class="samples"><?php foreach ($ex as $e): ?><li><?= $h($e) ?></li><?php endforeach ?></ul><?php endif ?><?php endif ?></td>
          <?php endforeach ?>
        </tr>
      <?php endforeach ?>
      </tbody>
    </table>
  </section>
<?php endforeach ?>
</main>
<script>
(function () {
  var q = document.getElementById('q');
  var rows = Array.prototype.slice.call(document.querySelectorAll('tbody tr'));
  q.addEventListener('input', function () {
    var v = q.value.trim().toLowerCase();
    rows.forEach(function (r) { r.hidden = v !== '' && r.textContent.toLowerCase().indexOf(v) === -1; });
    document.querySelectorAll('section').forEach(function (s) { s.hidden = s.querySelectorAll('tbody tr:not([hidden])').length === 0; });
  });
})();
</script>
</body>
</html>
<?php
$html = (string) ob_get_clean();
if (file_put_contents($out, $html) === false) { fwrite(STDERR, "cannot write $out\n"); exit(1); }
echo "wrote $out: $total strings\n";

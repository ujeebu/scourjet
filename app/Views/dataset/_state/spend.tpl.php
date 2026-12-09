<?php
/**
 * The search's spend on the command center's top line, beside the status pill (spec item 19): one short figure
 * (SpendSummary::view's short: "9,159 credits · $2.20", "Run 1 about 6,433 credits" before run 1, "Nothing spent yet"), a
 * button that opens a popover with the details as lines of their own, never cut: what the search spent (its planning in
 * it, charged when it was done; an old record's planning not charged yet beside it), its runs newest first (each its figure and new rows, opening on its own parts; the five newest,
 * the rest under "+N more"), where it went (the search's parts, largest first), the next run's estimate while one waits
 * ("Run 1, estimated: ..." before the first run, "Next run: ..."), and what the units mean (the legend: hosted "Credits
 * include AI"). cc-spend-pop.js opens and closes it, and keeps it and the runs opened in it open across this region's
 * swaps. The words are SpendSummary::view's ($wb['spend']); the run going on now and its own figure ride along as data,
 * for the run block the page follows live (cc-spend-live.js).
 *
 * Included by _state.tpl.php (region 'spend') in a scope of its own, with its $wb, $h and $oob.
 */
$spend = is_array($wb['spend'] ?? null) ? $wb['spend'] : null;
if ($spend === null) { return; }
$liveRun = (string) ($spend['liveRun'] ?? '');
$liveText = $liveRun !== '' ? (string) ($spend['runs'][$liveRun] ?? '') : '';
$legend = (string) ($spend['legend'] ?? '');
$short = (string) ($spend['short'] ?? '');
// The pill says it in a few characters, on one line ("20.9k cr · $5.02", SpendCopy::tiny); the words in full are its name
// and the popover's. Its first part and the rest after its " · ": where the top line has no room, the rest leaves the
// figure (cc-spend-pop.js).
$tiny = (string) ($spend['tiny'] ?? $short);
$cut = mb_strpos($tiny, ' · ');
[$main, $more] = $cut === false ? [$tiny, ''] : [mb_substr($tiny, 0, $cut), mb_substr($tiny, $cut)];
// The search's limits against what this start of it used (Workbook::gauges): the time bar along the top line's foot, and a
// meter each in the popover. A limit at 90% or more shows so (--near). Time ticks on the page while a run goes (workbook.js).
$g = is_array($wb['gauges'] ?? null) ? $wb['gauges'] : null;
$clock = static function (int $sec): string {
    $sec = max(0, $sec);
    return $sec >= 3600 ? sprintf('%d:%02d:%02d', intdiv($sec, 3600), intdiv($sec % 3600, 60), $sec % 60) : sprintf('%d:%02d', intdiv($sec, 60), $sec % 60);
};
$share = static fn(float $used, float $limit): float => $limit > 0 ? max(0.0, min(1.0, $used / $limit)) : 0.0;
$timeLive = !empty($wb['elapsedLive']);
$meters = [];
if ($g !== null) {
    [$rowsN, $rowsCap] = $g['rows'];
    [$credN, $credCap] = $g['credits'];
    [$timeN, $timeCap] = $g['time'];
    if ($rowsCap > 0) { $meters[] = ['rows', 'Rows', $share($rowsN, $rowsCap), number_format($rowsN) . ' / ' . \App\Lib\Account\CostDisplay::compact($rowsCap), number_format($rowsN) . ' of ' . number_format($rowsCap) . ' rows']; }
    if ($credCap > 0) { $meters[] = ['credits', 'Credits', $share($credN, $credCap), \App\Lib\Account\CostDisplay::compact($credN) . ' / ' . \App\Lib\Account\CostDisplay::compact($credCap), number_format((int) round($credN)) . ' of ' . number_format($credCap) . ' credits']; }
    if ($timeCap > 0) { $meters[] = ['time', 'Time', $share($timeN, $timeCap), $clock($timeN) . ' / ' . $clock($timeCap), $clock($timeN) . ' of ' . $clock($timeCap)]; }
}
$timeMeter = null;
foreach ($meters as $m) { if ($m[0] === 'time') { $timeMeter = $m; } }
$timeAttrs = $g !== null && $timeMeter !== null
    ? ' data-gauge-time data-elapsed="' . (int) $g['time'][0] . '" data-limit="' . (int) $g['time'][1] . '" data-live="' . ($timeLive ? '1' : '0') . '"' : '';
$runs = (array) ($spend['breakdown']['runs'] ?? []);
$parts = (array) ($spend['breakdown']['parts'] ?? []);
$shown = 5;   // the runs listed before "+N more"
$partList = static function (array $list, string $cls, string $attrs = '') use ($h): string {
    $out = '<ul class="' . $cls . '"' . $attrs . '>';
    foreach ($list as $p) {
        $out .= '<li class="cc-spend-row"><span class="cc-spend-row__l">' . $h($p['label']) . '</span> <span class="cc-spend-row__n">' . $h($p['amount']) . '</span></li>';
    }
    return $out . '</ul>';
};
$runItem = static function (array $r) use ($h, $partList): string {
    $cells = '<span class="cc-spend-row__l">Run ' . (int) $r['n'] . '</span> <span class="cc-spend-row__n cc-spend-row__c">' . $h($r['figure']) . '</span>'
        . ((string) $r['rows'] !== '' ? ' <span class="cc-spend-row__n cc-spend-row__r">' . $h($r['rows']) . '</span>' : '');
    if (!is_array($r['parts']) || $r['parts'] === []) {
        return '<li class="cc-spend-run"><span class="cc-spend-row cc-spend-row--run">' . $cells . '</span></li>';
    }
    return '<li class="cc-spend-run"><details class="cc-spend-run__x" data-key="run-' . $h($r['id']) . '"><summary class="cc-spend-row cc-spend-row--run" aria-label="' . $h($r['name']) . '">'
        . $cells . '</summary>' . $partList($r['parts'], 'cc-spend-list cc-spend-list--sub') . '</details></li>';
};
?>
<div id="cc-spend" class="cc-spend"<?= $oob ?> data-live-run="<?= $h($liveRun) ?>" data-live-text="<?= $h($liveText) ?>">
  <button class="cc-spend__fig" type="button" aria-expanded="false" aria-controls="cc-spend-pop" aria-label="<?= $h($tiny) ?>, what this search spent: <?= $h($short) ?>"><span class="cc-spend__main"><?= $h($main) ?></span><?php if ($more !== ''): ?><span class="cc-spend__more"><?= $h($more) ?></span><?php endif ?><svg class="cc-spend__chev" viewBox="0 0 16 16" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M4.5 6.5 8 10l3.5-3.5"/></svg></button>
  <div id="cc-spend-pop" class="cc-spend__pop" role="group" aria-label="Spend details" hidden>
    <p class="cc-spend-now"><?= $h($spend['line'] ?? '') ?></p>
    <?php if ($meters !== []): ?>
    <section class="cc-spend-sec cc-lim">
      <h3 id="cc-lim-h" class="cc-spend-h">Limits</h3>
      <ul class="cc-lim__list" aria-labelledby="cc-lim-h"><?php foreach ($meters as [$key, $label, $frac, $val, $said]): ?>
        <li class="cc-lim__m<?= $frac >= 0.9 ? ' cc-lim__m--near' : '' ?>"<?= $key === 'time' ? $timeAttrs : '' ?>><span class="cc-lim__l"><?= $h($label) ?></span><span class="cc-lim__bar" role="meter" aria-label="<?= $h($label) ?>" aria-valuemin="0" aria-valuemax="100" aria-valuenow="<?= (int) round($frac * 100) ?>" aria-valuetext="<?= $h($said) ?>"><span class="cc-lim__fill" style="inline-size: <?= round($frac * 100, 1) ?>%"></span></span><span class="cc-lim__n"><?= $h($val) ?></span></li>
      <?php endforeach ?></ul>
    </section>
    <?php endif ?>
    <?php if ($runs !== []): ?>
    <section class="cc-spend-sec">
      <h3 id="cc-spend-runs-h" class="cc-spend-h">Runs</h3>
      <ul class="cc-spend-list cc-spend-list--runs" aria-labelledby="cc-spend-runs-h"><?php foreach (array_slice($runs, 0, $shown) as $r) { echo $runItem($r); } ?></ul>
      <?php if (count($runs) > $shown): ?>
      <details class="cc-spend-more" data-key="more"><summary class="cc-spend-more__s">+<?= count($runs) - $shown ?> more</summary><ul class="cc-spend-list cc-spend-list--runs"><?php foreach (array_slice($runs, $shown) as $r) { echo $runItem($r); } ?></ul></details>
      <?php endif ?>
    </section>
    <?php endif ?>
    <?php if ($parts !== []): ?>
    <section class="cc-spend-sec">
      <h3 id="cc-spend-parts-h" class="cc-spend-h">Where it went</h3>
      <?= $partList($parts, 'cc-spend-list', ' aria-labelledby="cc-spend-parts-h"') ?>
    </section>
    <?php endif ?>
    <?php if ((string) ($spend['next'] ?? '') !== ''): ?>
    <p class="cc-spend-next"><?= $h($spend['next']) ?></p>
    <?php endif ?>
    <?php if ($legend !== ''): ?><p id="cc-spend-legend" class="cc-spend-legend"><?= $h($legend) ?></p><?php endif ?>
  </div>
  <?php if ($timeMeter !== null): /* the time limit as a bar along the top line's foot, its words on hover and in the popover */ ?>
  <span class="cc-time<?= $timeMeter[2] >= 0.9 ? ' cc-time--near' : '' ?>"<?= $timeAttrs ?> role="meter" aria-label="Time" aria-valuemin="0" aria-valuemax="100" aria-valuenow="<?= (int) round($timeMeter[2] * 100) ?>" aria-valuetext="<?= $h($timeMeter[4]) ?>" title="Time: <?= $h($timeMeter[4]) ?>"><span class="cc-time__fill" style="inline-size: <?= round($timeMeter[2] * 100, 1) ?>%"></span></span>
  <?php endif ?>
</div>

<?php
/**
 * Details, Log: this search's run events as the engine wrote them, oldest first, so the newest is
 * at the bottom, where the pane opens (details.js). Every line goes through LogRedactor first:
 * keys and tokens are hidden in both editions; hosted, other people's email addresses and the
 * server's file paths and addresses too (the hint under the lines says so).
 *
 * A line longer than 160 characters (a provider's answer, JSON) shows its start, with Show more
 * for the rest (details.js folds it; without the script the whole line shows); a whole JSON
 * answer opens formatted. Copy log copies every line as text, and each line has its own copy
 * button, shown on hover or focus where there is a pointer. Long words wrap inside the block, so
 * a phone never scrolls sideways.
 *
 * The lines are grouped by run: a line "Run 3" (the run's number on screen, the engine's cycle) before
 * each run's first line, and "Planning" before planning's steps (PlanningLog); Copy log copies the server's
 * lines with them, so a pasted log says which run each line is from. Each line carries its run (data-key) and
 * its seq (data-seq): the live stream adds the lines after the last one (details.js), never one twice. With
 * earlier lines than these, "Show earlier lines" at the top loads them (?before=key:seq: only the lines, $fragment).
 *
 * Vars: $events (RunEvent::toArray(), oldest first), $redactor (LogRedactor), $runNos (run id => its number),
 * $more (earlier lines exist), $fragment (only the lines: an earlier chunk), $logBase (the tab's own address)
 */
$h = static fn($v): string => htmlspecialchars((string) $v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$clock = static function (string $ts): string {
    try { return $ts === '' ? '' : (new \DateTimeImmutable($ts))->format('H:i:s'); } catch (\Throwable) { return ''; }
};
$fold = 160;
$lines = [];
$runNos = (array) ($runNos ?? []);
$lastRun = null;
$seen = [];
$count = 0;
foreach ($events as $e) {
    $runId = (string) ($e['runId'] ?? '');
    if ($runId !== $lastRun) {
        $lastRun = $runId;
        $no = isset($runNos[$runId]) ? (int) $runNos[$runId] : null;
        // A run's lines cut by a message of the person's ("You") go on under "Run N, continued", with no start time.
        $again = isset($seen[$runId]) && !\App\Lib\Harvester\Service\AssistLog::isAssist($runId);
        $seen[$runId] = true;
        $label = \App\Lib\Harvester\Service\LogView::heading($runId, $no, $again);
        $lines[] = ['sep' => true, 'label' => $label, 'run' => $no, 'key' => $runId, 'time' => $again ? '' : \App\Lib\LocalTime::tag((string) ($e['ts'] ?? ''), true), 'you' => \App\Lib\Harvester\Service\AssistLog::isAssist($runId)];
    }
    $count++;
    $msg = $redactor->line(trim((string) ($e['message'] ?? '')));
    $cr = (float) ($e['credits'] ?? 0);
    // What the line cost: a run's credits, or a message's AI (decision 12: in small text).
    $ai = \App\Lib\Harvester\Service\AssistLog::costOf((array) ($e['metrics'] ?? []));
    $credits = $cr > 0 ? 'credits=+' . rtrim(rtrim(number_format($cr, 2, '.', ''), '0'), '.') : ($ai !== '' ? 'AI: ' . $ai : '');
    $kind = \App\Lib\Harvester\Service\LogView::kind($e);
    $time = $clock((string) ($e['ts'] ?? ''));
    // A whole JSON answer after the line's words opens formatted, through the redactor again (a
    // value the JSON escaped is plain once decoded).
    $json = null;
    if (mb_strlen($msg) > $fold && preg_match('/[{\[]/', $msg, $m, PREG_OFFSET_CAPTURE) === 1) {
        $decoded = json_decode(substr($msg, $m[0][1]), true);
        if (is_array($decoded) && $decoded !== []) {
            // Indented by two spaces, not four: a phone's narrow pane keeps more of each value on its line.
            $pretty = (string) preg_replace_callback('/^ +/m', static fn(array $i): string => str_repeat(' ', intdiv(strlen($i[0]), 2)),
                (string) json_encode($decoded, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
            $json = [rtrim(substr($msg, 0, $m[0][1])), $redactor->line($pretty)];
        }
    }
    $lines[] = ['key' => $runId, 'seq' => (int) ($e['seq'] ?? 0), 'time' => $time, 'timeTag' => \App\Lib\LocalTime::tag((string) ($e['ts'] ?? ''), true), 'kind' => $kind, 'msg' => $msg, 'credits' => $credits, 'json' => $json, 'err' => ($e['type'] ?? '') === 'error',
        'since' => \App\Lib\Harvester\Campaign\StepStarted::isStarted($e) ? (string) ($e['ts'] ?? '') : '',
        'long' => mb_strlen($msg) > $fold, 'copy' => trim($time . ' ' . $kind . ' ' . $msg . ($credits !== '' ? ' ' . $credits : ''))];
}
$copyIcon = '<svg viewBox="0 0 16 16" fill="none" stroke="currentColor" stroke-width="1.5" stroke-linejoin="round" aria-hidden="true"><rect x="5.5" y="5.5" width="8" height="8" rx="1.5"/><path d="M10.5 3.5V3A1.5 1.5 0 0 0 9 1.5H4A1.5 1.5 0 0 0 2.5 3v5A1.5 1.5 0 0 0 4 9.5h.5"/></svg>';
?>
<?php
$more = !empty($more);
$first = null;
foreach ($lines as $l) { if (empty($l['sep'])) { $first = $l; break; } }
$earlier = $more && $first !== null
    ? '<li class="learlier"><button class="btn ghost sm" type="button" data-log-earlier data-before="' . $h($first['key'] . ':' . $first['seq']) . '">Show earlier lines</button></li>' : '';
$items = static function () use ($lines, $h, $copyIcon, $fold): void {
    foreach ($lines as $l):
        if (!empty($l['sep'])): ?>
        <li class="lsep" data-key="<?= $h($l['key']) ?>"<?= $l['run'] !== null ? ' data-run="' . (int) $l['run'] . '"' : '' ?> data-copy="<?= $h($l['label']) ?>"><span><?= $h($l['label']) ?></span><?php if ($l['time'] !== ''): ?> <small><?= !empty($l['you']) ? 'at' : 'started' ?> <?= $l['time'] /* LocalTime's tag */ ?></small><?php endif ?></li>
      <?php continue; endif;
        $cls = trim(($l['err'] ? 'err ' : '') . ($l['long'] ? 'long ' : '') . ($l['since'] !== '' ? 'step-now' : ''));   // step-now: a step still going (StepStarted)
        $tail = $l['credits'] !== '' ? ' <i>' . $h($l['credits']) . '</i>' : '';
      ?>
        <li<?= $cls !== '' ? ' class="' . $cls . '"' : '' ?> data-key="<?= $h($l['key']) ?>" data-seq="<?= (int) $l['seq'] ?>" data-copy="<?= $h($l['copy']) ?>"<?= $l['since'] !== '' ? ' data-since="' . $h($l['since']) . '"' : '' ?>>
          <span class="lmeta"><i><?= $l['timeTag'] /* LocalTime: the reader's clock */ ?></i> <?= $h($l['kind']) ?></span>
          <?php if (!$l['long']): ?>
            <span class="lmsg" dir="auto"><?= $h($l['msg']) ?><?= $tail ?></span>
          <?php else: ?>
            <span class="lmsg lshort" dir="auto"><?= $h(rtrim(mb_substr($l['msg'], 0, $fold - 20))) ?>…</span>
            <span class="lfull">
              <?php if ($l['json'] !== null): ?>
                <span class="lmsg" dir="auto"><?= $h($l['json'][0]) ?><?= $tail ?></span>
                <pre class="ljson"><?= $h($l['json'][1]) ?></pre>
              <?php else: ?>
                <span class="lmsg" dir="auto"><?= $h($l['msg']) ?><?= $tail ?></span>
              <?php endif ?>
            </span>
            <button class="lmore" type="button" aria-expanded="false" data-log-more>Show more</button>
          <?php endif ?>
          <button class="lcopy" type="button" data-log-copy-line aria-label="Copy this line" title="Copy this line"><?= $copyIcon ?></button>
        </li>
    <?php endforeach;
};
?>
<?php if (!empty($fragment)): ?>
<?= $earlier ?><?php $items() ?>
<?php else: ?>
  <section class="logtab" aria-label="<?= ($only ?? null) !== null ? 'This run\'s log' : 'Log' ?>"<?= ($only ?? null) !== null ? ' data-run="' . $h($only) . '"' : '' ?>>
    <?php if ($lines === []): ?><p class="hint" data-log-empty>No events yet. The lines show up here as the search works.</p><?php endif ?>
    <div class="log-bar"<?= $lines === [] ? ' hidden' : '' ?>>
      <span class="hint" data-log-count><?= number_format($count) ?> <?= $count === 1 ? 'line' : 'lines' ?>, newest at the bottom</span>
      <button class="btn ghost sm" type="button" data-log-copy>Copy log</button>
    </div>
    <?php /* A log region not read aloud (spec 2.6); the role sits on a wrapper so the list stays a list. */ ?>
    <div class="log-region" role="log" aria-live="off" aria-label="Log lines">
    <ol class="log" data-log<?= $lines === [] ? ' hidden' : '' ?>>
      <?= $earlier ?><?php $items() ?>
    </ol>
    </div>
    <button class="btn sm log-jump" type="button" data-log-jump hidden>Jump to newest</button>
    <p class="hint"><?= $redactor->hosted()
        ? "The engine's own lines for this search. Keys, email addresses other than yours, and the server's paths and addresses are hidden."
        : "The engine's own lines for this search. Keys and tokens are hidden." ?></p>
  </section>
<?php endif ?>

<?php
/**
 * One search in Home's "Your searches", in the home page's look: its name (with its schedule, or the planning step it is
 * on), its state, its rows, what it spent with the money under it (SpendCopy::listed: the figure, then the money; read
 * together they say its page's header, without "Spent"), and when it last changed (today's time, Yesterday, else the day,
 * in UTC). A search planning or running refreshes this row every 5 s (GET /searches/{id}/row?on=home); a finished one
 * carries no polling. On a phone the row is a card (sj.css).
 *
 * Available: $s (a SearchListing row).
 */
$h = static fn($v): string => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
$when = static function (string $iso): string {
    if ($iso === '') { return ''; }
    try { $d = (new \DateTimeImmutable($iso))->setTimezone(new \DateTimeZone('UTC')); } catch (\Throwable) { return ''; }
    $now = \App\Lib\Clock::now();
    if ($d->format('Y-m-d') === gmdate('Y-m-d', $now)) { return 'Today, ' . $d->format('H:i'); }
    if ($d->format('Y-m-d') === gmdate('Y-m-d', $now - 86400)) { return 'Yesterday'; }
    return $d->format('Y') === gmdate('Y', $now) ? $d->format('M j') : $d->format('M j, Y');
};
$id = rawurlencode((string) $s['id']);
$parts = (array) ($s['spendParts'] ?? []);
$poll = !empty($s['active']) ? ' hx-get="/searches/' . $h($id) . '/row?on=home" hx-trigger="every 5s" hx-swap="outerHTML"' : '';
$repeat = '<svg viewBox="0 0 16 16" fill="none" stroke="currentColor" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M2.5 7a5 5 0 0 1 9-2.6M13.5 9a5 5 0 0 1-9 2.6M11.5 1.8v2.8H8.7M4.5 14.2v-2.8h2.8"/></svg>';
?>
<a class="sx-row" href="/datasets/<?= $h($id) ?>" data-search-id="<?= $h($s['id']) ?>"<?= $poll ?>>
  <span class="sx-name"><b title="<?= $h($s['fullName'] ?? $s['name']) ?>"><?= $h(mb_substr((string) ($s['fullName'] ?? $s['name']), 0, 300)) ?></b><?php if ($s['step'] !== null): ?><small><?= $h($s['step']['label']) ?> <?php $step = $s['step']; include dirname(__DIR__) . '/dataset/_plan_steps.tpl.php'; ?></small><?php elseif ($s['schedule'] !== ''): ?><small><?= $repeat . $h($s['schedule']) ?></small><?php endif ?></span>
  <span class="sx-st"><i class="sx-pill <?= $h($s['pillClass']) ?>"><?= $h($s['pill']) ?></i></span>
  <span class="sx-num"><span class="n"><?= number_format((int) $s['rows']) ?></span><span class="u"> <?= (int) $s['rows'] === 1 ? 'row' : 'rows' ?></span></span>
  <?php if (($parts[0] ?? '') !== ''): ?><span class="sx-spent" data-search-spend><?= $h($parts[0]) ?><?php if (($parts[1] ?? '') !== ''): ?><small><span class="sx-sep">, </span><?= $h($parts[1]) ?></small><?php endif ?></span><?php else: ?><span class="sx-spent"></span><?php endif ?>
  <span class="sx-when"><?= $h($when((string) $s['activityAt'])) ?></span>
  <span class="sx-arrow" aria-hidden="true"><svg viewBox="0 0 16 16" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M6 3.5 10.5 8 6 12.5"/></svg></span>
</a>

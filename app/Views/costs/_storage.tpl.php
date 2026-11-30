<?php
/**
 * Usage, Storage: what the workspace's searches hold on the server, as StorageMeter last measured it (after each run, and
 * every search once a day): the account's figures, then each search with what it keeps until it is deleted, what goes by
 * itself and when the first of that goes. The 20 biggest first and Show all for the rest; the search box and the sort (size,
 * next expiry) work on the whole list; its header stays in view while the list scrolls. Both editions; it names no provider
 * and no model.
 *
 * Available: $storage (CostsController::storage: totals, rows, searches), $h
 */
use App\Lib\Harvester\Service\Usage\StorageFormat;

$storage = $storage ?? ['totals' => [], 'rows' => [], 'searches' => 0];
$st = (array) $storage['totals'] + ['used' => 0, 'kept' => 0, 'expiring' => 0, 'week' => 0, 'month' => 0, 'next' => null, 'searches' => 0];
$stRows = (array) $storage['rows'];
$stCap = 20;
$stCount = count($stRows);
$size = static fn($b): string => StorageFormat::size((int) $b);
$stCards = [
    [t('Storage used'), $size($st['used']), t('{count, plural, one {# search} other {# searches}}', ['count' => $stCount])],
    [t('Kept until you delete it'), $size($st['kept']), $st['used'] > 0 ? t('{pct}% of the total', ['pct' => (int) round($st['kept'] / $st['used'] * 100)]) : ''],
    [t('Expires on its own'), $size($st['expiring']), $st['next'] !== null ? t('first on {day}', ['day' => StorageFormat::day((int) $st['next'])]) : ''],
    [t('Frees up'), $size($st['week']), t('in the next 7 days, {size} within 30 days', ['size' => $size($st['month'])])],
];
?>
<div class="card store" id="sj-store">
  <?php if ($stRows === []): ?>
    <p class="empty-p"><?= $h((int) $storage['searches'] > 0 ? t('Each search shows here after its next run, and all of them within a day.') : t('Nothing stored yet. Your searches show here after their first run.')) ?></p>
  <?php else: ?>
    <div class="metrics">
      <?php foreach ($stCards as [$k, $v, $sub]): ?>
        <div class="metric">
          <div class="k"><?= $h($k) ?></div>
          <div class="v n"><?= $h($v) ?></div>
          <?php if ($sub !== ''): ?><div class="s"><?= $h($sub) ?></div><?php endif ?>
        </div>
      <?php endforeach ?>
    </div>
    <div class="store-tools sect">
      <label class="sr-only" for="sj-store-q"><?= $h(t('Find a search')) ?></label>
      <input id="sj-store-q" type="search" placeholder="<?= ta('Find a search') ?>" autocomplete="off">
      <span class="seg" role="radiogroup" aria-label="<?= ta('Sort by') ?>">
        <button type="button" role="radio" aria-checked="true" tabindex="0" data-sort="size"><?= $h(t('Size')) ?></button>
        <button type="button" role="radio" aria-checked="false" tabindex="-1" data-sort="next"><?= $h(t('Next expiry')) ?></button>
      </span>
    </div>
    <table class="store-table" id="sj-store-list" data-cap="<?= $stCap ?>">
      <thead>
        <tr><th scope="col"><?= $h(t('Search', [], 'storage list')) ?></th><th scope="col" class="num"><?= $h(t('Kept')) ?></th><th scope="col" class="num"><?= $h(t('Expiring')) ?></th><th scope="col" class="num"><?= $h(t('Next expiry')) ?></th></tr>
      </thead>
      <tbody>
        <?php foreach ($stRows as $i => $r): ?>
          <tr data-name="<?= $h(mb_strtolower((string) $r['fullName'])) ?>" data-size="<?= (int) $r['total'] ?>" data-next="<?= $r['next'] !== null ? (int) $r['next'] : '' ?>"<?= $i >= $stCap ? ' hidden' : '' ?>>
            <td class="nm"><a href="/datasets/<?= $h($r['id']) ?>" title="<?= $h($r['fullName']) ?>"><?= $h($r['name']) ?></a></td>
            <td class="num n"><?= $h($size($r['kept'])) ?></td>
            <td class="num n"><?= $h($size($r['expiring'])) ?></td>
            <td class="num n"><?= $h($r['next'] !== null ? StorageFormat::day((int) $r['next']) : t('None', [], 'next expiry')) ?></td>
          </tr>
        <?php endforeach ?>
      </tbody>
    </table>
    <p class="empty-p" id="sj-store-none" hidden><?= $h(t('No searches match.')) ?></p>
    <?php if ($stCount > $stCap): ?>
      <div class="moreline">
        <button type="button" class="textbtn" id="sj-store-all" aria-expanded="false" aria-controls="sj-store-list"
          data-more="<?= ta('Show all {count} searches', ['count' => $stCount]) ?>" data-less="<?= ta('Show fewer') ?>"><?= $h(t('Show all {count} searches', ['count' => $stCount])) ?></button>
      </div>
    <?php endif ?>
  <?php endif ?>
</div>

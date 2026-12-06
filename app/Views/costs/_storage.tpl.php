<?php
/**
 * Usage, Storage: what the workspace's searches hold on the server, as StorageMeter last measured it (after each run, and
 * every search once a day). Gauges first: self-hosted, the disk the storage is on (ScourJet's data, everything else on that
 * disk, free; none when the disk cannot be read, and never hosted, where storage has no per-account limit); what the
 * searches store, kept until it is deleted against what expires on its own; and what frees up on its own within 7 days,
 * within 30 and later, with the day the first of it goes. Then each search with what it keeps until it is deleted, what
 * goes by itself and when the first of that goes. The 20 biggest first and Show all for the rest; the search box and the
 * sort (size, next expiry) work on the whole list; its header stays in view while the list scrolls. Both editions; it names
 * no provider and no model.
 *
 * Available: $storage (CostsController::storage: totals, rows, searches, disk), $h
 */
use App\Lib\Harvester\Service\Usage\StorageFormat;

$storage = (array) ($storage ?? []) + ['totals' => [], 'rows' => [], 'searches' => 0, 'disk' => null];
$st = (array) $storage['totals'] + ['used' => 0, 'kept' => 0, 'expiring' => 0, 'week' => 0, 'month' => 0, 'next' => null, 'searches' => 0];
$stRows = (array) $storage['rows'];
$stCap = 20;
$stCount = count($stRows);
$size = static fn($b): string => StorageFormat::size((int) $b);
// A part's width in a bar, in % of its whole (a part that holds anything keeps a few pixels: sj.css).
$share = static fn(int $part, int $whole): string => $whole > 0 ? rtrim(rtrim(number_format(max(0, $part) / $whole * 100, 2, '.', ''), '0'), '.') : '0';
$disk = is_array($storage['disk']) ? $storage['disk'] : null;
$expiring = (int) $st['expiring'];
$frees = [[t('Within 7 days'), (int) $st['week']], [t('Within 30 days'), (int) $st['month']], [t('Later'), max(0, $expiring - (int) $st['month'])]];
?>
<div class="card store" id="sj-store">
  <?php if ($stRows === []): ?>
    <p class="empty-p"><?= $h((int) $storage['searches'] > 0 ? t('Each search shows here after its next run, and all of them within a day.') : t('Nothing stored yet. Your searches show here after their first run.')) ?></p>
  <?php else: ?>
    <div class="sgauges">
      <?php if ($disk !== null): ?>
        <div class="sgauge">
          <div class="ph"><h3><?= $h(t('Disk')) ?></h3><span class="hint n"><?= $h($size($disk['total'])) ?></span></div>
          <div class="pstack" role="img" aria-label="<?= ta('Disk, {total}: {scourjet} ScourJet, {other} other, {free} free', ['total' => $size($disk['total']),
            'scourjet' => $size($disk['scourjet']), 'other' => $size($disk['other']), 'free' => $size($disk['free'])]) ?>"><?php
            foreach ([['pc2', $disk['scourjet']], ['pc0', $disk['other']], ['pc4', $disk['free']]] as [$c, $b]): if ((int) $b > 0): ?><i class="<?= $c ?>" style="width:<?= $share((int) $b, (int) $disk['total']) ?>%"></i><?php endif; endforeach ?></div>
          <div class="slegend">
            <span><span class="sw pc2"></span><?= $h(t('{size} ScourJet', ['size' => $size($disk['scourjet'])])) ?></span>
            <span><span class="sw pc0"></span><?= $h(t('{size} other', ['size' => $size($disk['other'])])) ?></span>
            <span><span class="sw pc4"></span><?= $h(t('{size} free', ['size' => $size($disk['free'])])) ?></span>
          </div>
        </div>
      <?php endif ?>
      <div class="sgauge">
        <div class="ph"><h3><?= $h(t('What you store')) ?></h3><span class="hint n"><?= $h($size($st['used'])) ?></span></div>
        <div class="pstack" role="img" aria-label="<?= ta('What you store, {total}: {kept} kept until you delete it, {expiring} expires on its own', ['total' => $size($st['used']),
          'kept' => $size($st['kept']), 'expiring' => $size($expiring)]) ?>"><?php
          foreach ([['pc2', (int) $st['kept']], ['pc1', $expiring]] as [$c, $b]): if ($b > 0): ?><i class="<?= $c ?>" style="width:<?= $share($b, (int) $st['used']) ?>%"></i><?php endif; endforeach ?></div>
        <div class="slegend">
          <span><span class="sw pc2"></span><?= $h(t('{size} kept until you delete it', ['size' => $size($st['kept'])])) ?></span>
          <span><span class="sw pc1"></span><?= $h(t('{size} expires on its own', ['size' => $size($expiring)])) ?></span>
        </div>
      </div>
      <div class="sgauge">
        <div class="ph"><h3><?= $h(t('Frees up on its own')) ?></h3><?php if ($expiring > 0 && $st['next'] !== null): ?><span class="hint n"><?= $h(t('first on {day}', ['day' => StorageFormat::day((int) $st['next'])])) ?></span><?php endif ?></div>
        <?php if ($expiring > 0): ?>
          <div class="sfrees">
            <?php foreach ($frees as [$label, $b]): ?>
              <span class="nm"><?= $h($label) ?></span>
              <span class="pstack" role="img" aria-label="<?= ta('{label}: {size} of {total}', ['label' => $label, 'size' => $size($b), 'total' => $size($expiring)]) ?>"><?php if ($b > 0): ?><i class="pc1" style="width:<?= $share($b, $expiring) ?>%"></i><?php endif ?></span>
              <span class="num n"><?= $h($size($b)) ?></span>
            <?php endforeach ?>
          </div>
        <?php else: ?>
          <p class="hint"><?= $h(t('Nothing is set to expire.')) ?></p>
        <?php endif ?>
      </div>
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

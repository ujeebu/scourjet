<?php
/**
 * The Share dialog's body (ShareController, swapped into #share-dlg in the workbook; share-dialog.js opens and closes it).
 * The preview of what a link shows (the confirmed rows, the columns, the columns left out and why), then Create link; once
 * made, the link with Copy; below, the search's other links (created, views, last viewed, expires) with Copy, Update and
 * Revoke, the first CAP and "Show all" for the rest. A search that is not shared says why instead of the preview.
 *
 * Available: $sd {id, copy (FrozenCopy's, or null), refusal, made (the token just made, or ''), base, links, msg [level,
 * text], maxRows}.
 */
use App\Lib\Share\PublicPages;

$h = static fn($v): string => htmlspecialchars((string) $v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$sd = (array) $sd;
$id = rawurlencode((string) $sd['id']);
$copy = is_array($sd['copy'] ?? null) ? $sd['copy'] : null;
$made = (string) ($sd['made'] ?? '');
$links = array_values(array_filter((array) ($sd['links'] ?? []), static fn(array $l): bool => ($l['token'] ?? '') !== $made));
$url = static fn(string $token): string => (string) $sd['base'] . '/s/' . $token;
[$level, $said] = array_pad((array) ($sd['msg'] ?? []), 2, '');
$cap = 5;
?>
<div class="mh">
  <h3 id="share-title">Share</h3>
  <button type="button" class="x" data-share-close aria-label="Close">✕</button>
</div>
<?php if ($said !== ''): ?>
  <p class="msg <?= $level === 'err' ? 'err' : 'ok' ?>" role="<?= $level === 'err' ? 'alert' : 'status' ?>"><?= $h($said) ?></p>
<?php endif ?>
<?php if ($copy === null): ?>
  <p class="msg info" role="status"><?= $h($sd['refusal'] ?? '') ?></p>
<?php else:
  $shown = count((array) $copy['rows']);
  $total = (int) ($copy['total'] ?? $shown);
?>
  <dl class="shd-prev">
    <div><dt>Confirmed rows</dt><dd class="n"><?= $shown < $total ? number_format($shown) . ' of ' . number_format($total) : number_format($total) ?></dd></div>
    <div><dt>Columns</dt><dd><?= $h(implode(', ', array_column((array) $copy['columns'], 'label'))) ?></dd></div>
    <?php if (($copy['removed'] ?? []) !== []): ?>
    <div><dt>Left out</dt><dd><ul class="shd-out"><?php foreach ((array) $copy['removed'] as $r): ?><li><?= $h($r['label']) ?> <small><?= $h($r['why']) ?></small></li><?php endforeach ?></ul></dd></div>
    <?php endif ?>
  </dl>
  <?php if ($made !== ''): ?>
  <div class="shd-link">
    <input id="share-url" type="text" readonly value="<?= $h($url($made)) ?>" aria-label="Link to share" data-share-url>
    <button type="button" class="btn sm" data-share-copy="<?= $h($url($made)) ?>">Copy</button>
  </div>
  <?php else: ?>
  <form class="shd-create" method="post" action="/datasets/<?= $h($id) ?>/share" hx-post="/datasets/<?= $h($id) ?>/share" hx-target="#share-dlg" hx-swap="innerHTML">
    <button type="submit" class="btn primary sm" data-busy="Creating…">Create link</button>
  </form>
  <?php endif ?>
<?php endif ?>
<?php if ($links !== []): ?>
  <h4 class="shd-h">Links</h4>
  <ul class="shd-links">
    <?php foreach ($links as $i => $l):
      $t = (string) $l['token'];
      $made_on = PublicPages::shortDay((string) $l['created']);
      $views = (int) ($l['views']['count'] ?? 0);
      $last = PublicPages::shortDay((string) ($l['views']['last'] ?? ''));
      $base = '/datasets/' . $h($id) . '/share/' . $h($t);
    ?>
    <li class="shd-row<?= empty($l['live']) ? ' off' : '' ?>"<?= $i >= $cap ? ' hidden data-share-more-row' : '' ?>>
      <p class="shd-when">
        <span>Created <?= $h($made_on) ?></span>
        <span class="n"><?= number_format($views) ?> <?= $views === 1 ? 'view' : 'views' ?><?= $last !== '' ? ', last ' . $h($last) : '' ?></span>
        <span><?= !empty($l['live']) ? 'Expires ' : 'Expired ' ?><?= $h(PublicPages::shortDay((string) $l['expires'])) ?></span>
      </p>
      <div class="shd-acts">
        <button type="button" class="btn ghost sm" data-share-copy="<?= $h($url($t)) ?>" aria-label="Copy the link created <?= $h($made_on) ?>"<?= empty($l['live']) ? ' hidden' : '' ?>>Copy</button>
        <form method="post" action="<?= $base ?>/update" hx-post="<?= $base ?>/update" hx-target="#share-dlg" hx-swap="innerHTML">
          <button type="submit" class="btn ghost sm" data-busy="Updating…" aria-label="Update the link created <?= $h($made_on) ?>">Update</button>
        </form>
        <form method="post" action="<?= $base ?>/revoke" hx-post="<?= $base ?>/revoke" hx-target="#share-dlg" hx-swap="innerHTML"
              data-confirm="Anyone who has this link can't open it any more." data-confirm-title="Revoke this link?" data-confirm-ok="Revoke" data-confirm-variant="danger">
          <button type="submit" class="btn ghost sm" data-busy="Revoking…" aria-label="Revoke the link created <?= $h($made_on) ?>">Revoke</button>
        </form>
      </div>
    </li>
    <?php endforeach ?>
  </ul>
  <?php if (count($links) > $cap): ?>
  <button type="button" class="textbtn shd-more" data-share-more>Show all <?= count($links) ?></button>
  <?php endif ?>
<?php endif ?>

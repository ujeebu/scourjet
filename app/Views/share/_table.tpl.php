<?php
/**
 * A frozen copy's rows as a read-only table in the workbook's look (a share link's page, an example's page): a filter box,
 * sort by column, a sticky header, PAGE rows at first and "Show more" for as many again (public-table.js; without scripts
 * every row shows). Each value is plain text, escaped, written in its own direction (dir="auto"), and links to the page it
 * came from. The table scrolls inside its own box; the page never does.
 *
 * Needs $copy (FrozenCopy's copy) and $h. Its words are in the page's language (an example's page in French or Spanish):
 * the script's count line too, from data-pt-words (ICU messages; none on an English page, which keeps the script's own).
 */
$ptCols = array_values((array) ($copy['columns'] ?? []));
$ptRows = array_values((array) ($copy['rows'] ?? []));
$ptN = count($ptRows);
$ptPage = 50;
$ptHost = static fn(string $u): string => strtolower((string) parse_url($u, PHP_URL_HOST));
?>
<?php
$ptWords = \App\Lib\I18n\Lang::isSource() ? '' : ' data-pt-words="' . $h((string) json_encode([
    'lang' => \App\Lib\I18n\Lang::tag(),
    'rows' => \App\Lib\I18n\Text::raw('{count, plural, one {# row} other {# rows}}'),
    'showing' => \App\Lib\I18n\Text::raw('Showing {shown} of {total, plural, one {# row} other {# rows}}'),
    'match' => \App\Lib\I18n\Text::raw('{matched} of {total, plural, one {# row matches} other {# rows match}}'),
], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)) . '"';
?>
<section class="pt" data-pt data-page="<?= $ptPage ?>" aria-label="<?= ta('Rows') ?>"<?= $ptWords ?>>
  <div class="pt-tools">
    <label class="pt-filter">
      <span class="sr-only"><?= th('Filter rows') ?></span>
      <svg viewBox="0 0 16 16" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" aria-hidden="true"><circle cx="7" cy="7" r="4.5"/><path d="m10.5 10.5 3 3"/></svg>
      <input type="search" placeholder="<?= ta('Filter rows') ?>" autocomplete="off" spellcheck="false" data-pt-filter aria-controls="pt-body">
    </label>
    <span class="pt-count n" data-pt-count role="status" aria-live="polite"><?= th('{count, plural, one {# row} other {# rows}}', ['count' => $ptN]) ?></span>
  </div>
  <div class="pt-box" tabindex="0" role="region" aria-label="<?= ta('Table') ?>">
    <table class="pt-table">
      <thead>
        <tr>
          <?php foreach ($ptCols as $i => $c): ?>
          <th scope="col" aria-sort="none"><button type="button" data-pt-sort="<?= (int) $i ?>"><span dir="auto"><?= $h($c['label'] ?? $c['name'] ?? '') ?></span><svg class="pt-arrow" viewBox="0 0 12 12" fill="none" stroke="currentColor" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M3.5 4.75 6 2.25l2.5 2.5M3.5 7.25 6 9.75l2.5-2.5"/></svg></button></th>
          <?php endforeach ?>
        </tr>
      </thead>
      <tbody id="pt-body">
        <?php foreach ($ptRows as $r => $cells): ?>
        <tr data-row<?= $r >= $ptPage ? ' hidden' : '' ?>>
          <?php foreach ((array) $cells as $cell): $v = (string) ($cell[0] ?? ''); $u = (string) ($cell[1] ?? ''); $web = preg_match('#^https?://#i', $u) === 1; ?>
          <td<?= $v === '' ? ' class="miss"' : '' ?>><?php if ($v !== '' && $web): ?><a href="<?= $h($u) ?>" target="_blank" rel="nofollow noopener noreferrer" dir="auto" title="<?= ta('Source: {host}', ['host' => $ptHost($u)]) ?>"><?= $h($v) ?></a><?php elseif ($v !== ''): ?><span dir="auto"><?= $h($v) ?></span><?php endif ?></td>
          <?php endforeach ?>
        </tr>
        <?php endforeach ?>
      </tbody>
    </table>
  </div>
  <button class="btn ghost sm pt-more" type="button" data-pt-more<?= $ptN > $ptPage ? '' : ' hidden' ?>><?= th('Show more') ?></button>
</section>

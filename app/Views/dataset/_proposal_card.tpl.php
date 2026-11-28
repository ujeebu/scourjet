<?php
/**
 * A proposal card (ProposalCard): changes the person answers before they apply, the one partial for every such card (the
 * planner's changes between runs, #wb-proposals; a change in words and the engine's assistant's proposals in the command
 * center's feed, .cc-proposal). A titled card, named by its title (a region as a section, a group as a div: a feed may hold
 * many), its hint and what it affects, each change a line (_change_line: its reason, or what it changes from and to, its
 * detail folded) with its own actions, then the card's actions, or, once answered, what the answer said in their place.
 * With nothing to say (no title) it stays on the page, empty and hidden, for an answer's regions to put back.
 * proposal-card.js keeps keyboard focus on the card after an answer.
 *
 * Vars: $card (ProposalCard's view), $h (the escaper), $oob ('' or ' hx-swap-oob="true"'). Included in a scope of its own
 * (a closure), so nothing set here reaches the page that includes it.
 */
$items = (array) ($card['items'] ?? []);
$tag = ($card['tag'] ?? 'section') === 'div' ? 'div' : 'section';
$cid = (string) $card['id'];
$titleId = $cid . '-title';
$data = '';
foreach ((array) ($card['data'] ?? []) as $k => $v) { $data .= ' data-' . $h($k) . '="' . $h($v) . '"'; }
$attrs = ' id="' . $h($cid) . '" class="' . $h(trim(($card['class'] ?? '') . ' cc-card')) . '" data-proposal-card' . $data . $oob;
$answered = (string) ($card['answered'] ?? '');
$act = static function (array $a) use ($h): string {
    $cls = ($a['style'] ?? '') === 'primary' ? 'btn sm' : 'btn ghost sm';
    $name = ($a['name'] ?? '') !== '' ? ' aria-label="' . $h($a['name']) . '"' : '';
    if (isset($a['fill'])) {
        // cc.js puts the words in the prompt; without a script the link still leads there.
        return '<a class="' . $cls . '" href="#cmp-text" data-cc-fill="' . $h($a['fill']) . '"' . $name . '>' . $h($a['label']) . '</a>';
    }
    $fields = '';
    foreach ((array) ($a['fields'] ?? []) as $k => $v) { $fields .= '<input type="hidden" name="' . $h($k) . '" value="' . $h($v) . '">'; }
    return '<form class="inline" method="post" action="' . $h($a['post']) . '" hx-post="' . $h($a['post']) . '" hx-target="' . $h($a['target']) . '" hx-swap="outerHTML">'
        . $fields . '<button class="' . $cls . '" type="submit" data-busy="' . $h($a['busy']) . '"' . $name . '>' . $h($a['label']) . '</button></form>';
};
?>
<?php if ((string) ($card['title'] ?? '') === ''): ?>
<<?= $tag ?><?= $attrs ?> hidden></<?= $tag ?>>
<?php else: ?>
<<?= $tag ?><?= $attrs ?><?= $tag === 'div' ? ' role="group"' : '' ?> aria-labelledby="<?= $h($titleId) ?>">
  <h3 class="cc-card-t" id="<?= $h($titleId) ?>"><?= $h($card['title']) ?></h3>
  <?php if (($card['hint'] ?? '') !== ''): ?><p class="hint" dir="auto"><?= $h($card['hint']) ?></p><?php endif ?>
  <?php if (($card['effect'] ?? '') !== ''): ?><p class="hint pr-effect"><?= $h($card['effect']) ?></p><?php endif ?>
  <?php if ($items !== []): ?>
  <ul class="pr-list">
    <?php foreach ($items as $it): ?>
    <li<?= isset($it['to']) ? ' class="pr-change"' : '' ?> data-proposal="<?= $h($it['key']) ?>">
      <?php (static function (array $line, \Closure $h): void { include __DIR__ . '/_change_line.tpl.php'; })($it, $h) ?>
      <?php if (($it['actions'] ?? []) !== []): ?><span class="pr-acts"><?= implode('', array_map($act, (array) $it['actions'])) ?></span><?php endif ?>
    </li>
    <?php endforeach ?>
  </ul>
  <?php endif ?>
  <?php if ($answered !== ''): ?>
  <p class="cc-sys cc-answered" role="status"><span class="dot" aria-hidden="true"></span><span dir="auto"><?= $h($answered) ?></span></p>
  <?php if (($card['answeredActions'] ?? []) !== []): /* what can still be done once answered (Undo, until it takes effect) */ ?>
  <div class="pr-all"><?= implode('', array_map($act, (array) $card['answeredActions'])) ?></div>
  <?php endif ?>
  <?php elseif (($card['actions'] ?? []) !== []): ?>
  <div class="pr-all"><?= implode('', array_map($act, (array) $card['actions'])) ?></div>
  <?php endif ?>
</<?= $tag ?>>
<?php endif ?>

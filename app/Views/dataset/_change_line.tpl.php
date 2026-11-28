<?php
/**
 * One change as a line, the same wherever a change is shown (a proposal card's items, _proposal_card; the plan card's
 * "Changed since the last plan", _plan_card): what it is (or the change's label alone), from what to what (the before struck
 * through, then an arrow the eye reads and "changes to" a screen reader says, then the after), why under it, and its detail
 * (the searches it removes, adds or skips) folded under its own label.
 *
 * Vars: $line {label, from?, to?, why?, detail?: list<string>, detailLabel?}, $h (the escaper). Included in a scope of its own.
 */
$why = (string) ($line['why'] ?? '');
$detail = array_values(array_filter(array_map('strval', (array) ($line['detail'] ?? [])), static fn(string $d): bool => $d !== ''));
?><span class="pr-t"><span class="pr-l" dir="auto"><?= $h($line['label'] ?? '') ?></span><?php if (isset($line['to'])): ?> <span class="pr-ch" dir="auto"><?php if ((string) ($line['from'] ?? '') !== ''): ?><s><?= $h($line['from']) ?></s><span aria-hidden="true"> → </span><span class="sr-only"> changes to </span><?php endif ?><?= $h($line['to']) ?></span><?php endif ?><?php if ($why !== ''): ?><small class="pr-why" dir="auto"><?= $h($why) ?></small><?php endif ?></span><?php if ($detail !== []): ?><details class="pr-more"><summary><?= $h($line['detailLabel'] ?? 'See the searches') ?></summary><ul class="pr-detail"><?php foreach ($detail as $d): ?><li dir="auto"><?= $h($d) ?></li><?php endforeach ?></ul></details><?php endif ?>

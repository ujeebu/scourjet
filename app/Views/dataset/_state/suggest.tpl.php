<?php
/**
 * An engine v2 search's reconsideration suggestions (the parked reconsider_cards), in the command center's feed: one card
 * each (ProposalCard::forSuggestion, the one proposal card partial), newest first; the first CAP shown, the rest under
 * "Show N more". Empty and hidden while there is none, for an answer's regions to put back.
 *
 * Included by _state.tpl.php (region 'suggest') in a scope of its own, with its $wb, $h and $oob.
 */
$cards = array_values(array_filter((array) ($wb['suggestionCards'] ?? []), 'is_array'));
$cap = 3;
$card = static function (array $card) use ($h): void {
    $oob = '';
    include dirname(__DIR__) . '/_proposal_card.tpl.php';
};
?>
<div id="wb-suggest" class="cc-suggest"<?= $oob ?><?= $cards === [] ? ' hidden' : '' ?>>
  <?php foreach (array_slice($cards, 0, $cap) as $c) { $card($c); } ?>
  <?php if (count($cards) > $cap): ?>
  <details class="cc-suggest-more">
    <summary>Show <?= count($cards) - $cap ?> more</summary>
    <?php foreach (array_slice($cards, $cap) as $c) { $card($c); } ?>
  </details>
  <?php endif ?>
</div>

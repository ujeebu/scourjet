<?php
/**
 * The planner's changes after a run, waiting for the person (spec item 2: change_cards, or strategy_approval), in the
 * command center's feed: "Suggested for run N", each with Apply, Edit and Skip, all at once too with two or more; nothing
 * changes until Apply (POST /datasets/{id}/proposals, accept[] and skip[], an id or "all"; the answer is the state's
 * regions). Its view is the state's proposalCard (ProposalCard::betweenRuns, made with the state: Workbook), its markup the
 * one proposal card partial; with none open the card is there, empty and hidden.
 *
 * Included by _state.tpl.php (region 'proposals') in a scope of its own, with its $wb, $h and $oob.
 */
$card = is_array($wb['proposalCard'] ?? null) ? $wb['proposalCard'] : ['id' => 'wb-proposals', 'class' => 'proposals', 'title' => ''];
(static function (array $card, \Closure $h, string $oob): void { include dirname(__DIR__) . '/_proposal_card.tpl.php'; })($card, $h, $oob);

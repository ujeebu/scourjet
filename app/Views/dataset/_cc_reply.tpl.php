<?php
/**
 * One exchange in the command center's feed (spec 6.4): the person's words, then ScourJet's typed reply (AssistReply),
 * all inline:
 *   answer        the text, its facts, links that filter the table, its sources, what it cost; the views it opens
 *                 (details.js) and, with resend, "Send it as a change" (the words sent again as a change, cc-resend.js)
 *   note          what happened, a chip with the note's status ("Waiting for the next run", "Used in run N", "Deleted"), with
 *                 ask "Ask it as a question" (the words sent again as a question, cc-resend.js) and, while it stands, Delete note
 *                 (_cc_note_delete)
 *   proposal      the one proposal card (_proposal_card, its view ProposalCard::forReply: $card): the summary, its note,
 *                 each change (what, from, to, its searches folded), its effect, its answers (Apply or Save as a note,
 *                 Read it again, Edit, Skip: posted back); once answered (`answered`), that line in their place
 *   plan_changed  what happened; the plan card's lines it names are marked "Changed" (cc.js)
 *   command       a one-line system message, marked with its name (data-cc-reply: a note's deletion, cc-note-delete.js)
 *   ask           the questions a change typed after a run asks first (SteerAsk), on the question card a new search asks on
 *                 (_question_card): open, answered (each question and its answer), or not open any more
 *   clarify       a question with its options as buttons (each sends that answer), like the question card
 *   refused       why, with the usage policy's link (and, hosted, the review's); the words stay in the prompt
 * A reply that answered the prompt carries data-cmp-ok, so the prompt clears; a refusal does not.
 *
 * Vars: $words (the person's message, '' for none), $reply (a clean AssistReply, plus cost: what its AI cost, said),
 * $datasetId, $wb (the state, for a note's chip; optional), $live (rendered as the prompt's answer: true), $card (a
 * proposal's card view, ProposalCard::forReply; null for any other reply)
 */
$h = static fn($v): string => htmlspecialchars((string) $v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$kind = (string) ($reply['kind'] ?? 'command');
$id = rawurlencode((string) $datasetId);
$wb = $wb ?? null;
$ok = $kind !== 'refused' && !empty($live);
$cost = (string) ($reply['cost'] ?? '');
?>
<div class="cc-x" data-cc-kind="<?= $h($kind) ?>"<?= $ok ? ' data-cmp-ok' : '' ?>>
  <?php if (trim((string) $words) !== ''): ?><p class="cc-you" dir="auto"><span class="sr-only">You: </span><?= nl2br($h(trim((string) $words))) ?></p><?php endif ?>
  <?php if ($kind === 'command'): ?>
    <p class="cc-sys" role="status" data-cc-reply="<?= $h($reply['name'] ?? '') ?>"><span class="dot" aria-hidden="true"></span><span dir="auto"><?= $h($reply['result'] ?? '') ?></span></p>
  <?php else: ?>
  <div class="cc-said">
    <span class="cc-who">ScourJet</span>
    <?php if ($kind === 'answer'): ?>
      <div class="cc-bubble" role="status">
        <p dir="auto"><?= nl2br($h($reply['text'] ?? '')) ?></p>
        <?php if (($reply['facts'] ?? []) !== []): ?><dl class="cc-facts"><?php foreach ($reply['facts'] as $f): ?><div><dt><?= $h($f['label']) ?></dt><dd dir="auto"><?= $h($f['value']) ?></dd></div><?php endforeach ?></dl><?php endif ?>
        <?php if (($reply['links'] ?? []) !== []): ?><p class="cc-links"><?php foreach ($reply['links'] as $l): ?><button class="textbtn" type="button" data-cc-filter="<?= $h((string) json_encode($l['filter'])) ?>"><?= $h($l['label']) ?></button><?php endforeach ?></p><?php endif ?>
        <?php if (($reply['sources'] ?? []) !== []): ?><ul class="cc-sources" aria-label="Sources"><?php foreach ($reply['sources'] as $src): ?><li><a href="<?= $h($src['url']) ?>" target="_blank" rel="noopener noreferrer" dir="auto"><?= $h($src['title'] !== '' ? $src['title'] : $src['url']) ?></a></li><?php endforeach ?></ul><?php endif ?>
        <?php $resend = !empty($reply['resend']) && trim((string) $words) !== ''; if (($reply['views'] ?? []) !== [] || $resend): ?><p class="cc-links"><?php
          foreach ((array) ($reply['views'] ?? []) as $v): ?><button class="textbtn" type="button" data-details="<?= $h($v['view']) ?>"><?= $h($v['label']) ?></button><?php endforeach;
          if ($resend): ?><button class="textbtn" type="button" data-cc-resend="<?= $h(trim((string) $words)) ?>"><?= $h(\App\Lib\Harvester\Service\AssistReply::RESEND_LABEL) ?></button><?php endif ?></p><?php endif ?>
      </div>
      <?php $c = (float) ($reply['credits'] ?? 0); if ($c > 0 || $cost !== ''): ?><span class="cc-cost"><?= $c > 0 ? $h(number_format((int) ceil($c)) . ((int) ceil($c) === 1 ? ' credit' : ' credits')) : 'AI: ' . $h($cost) ?></span><?php endif ?>
    <?php elseif ($kind === 'note'):
      $chip = is_array($wb) ? \App\Lib\Harvester\Service\CommandFeed::noteStatus($wb, (string) ($reply['note_id'] ?? ''), (string) $words) : null;
      $chipText = $chip['status'] ?? (($reply['status'] ?? '') === 'applied_to_run' ? 'Applied to this run' : 'Waiting for the next run');
    ?>
      <div class="cc-bubble" role="status">
        <p dir="auto"><?= $h($reply['text'] ?? '') ?></p>
        <span class="cc-chip<?= !empty($chip['used']) ? ' used' : '' ?><?= !empty($chip['deleted']) ? ' deleted' : '' ?>" data-note-id="<?= $h($reply['note_id'] ?? '') ?>"><?= $h($chipText) ?></span>
        <?php if (!empty($reply['ask']) && trim((string) $words) !== ''): ?><p class="cc-links"><button class="textbtn" type="button" data-cc-ask="<?= $h(trim((string) $words)) ?>"><?= $h(\App\Lib\Harvester\Service\AssistReply::ASK_LABEL) ?></button></p><?php endif ?>
      </div>
      <?php if ($cost !== ''): ?><span class="cc-cost">AI: <?= $h($cost) ?></span><?php endif ?>
      <?php if (($chip['id'] ?? '') !== '' && empty($chip['deleted'])) { (static function (\Closure $h, string $datasetId, string $noteId, string $text): void { include __DIR__ . '/_cc_note_delete.tpl.php'; })($h, (string) $datasetId, (string) $chip['id'], (string) $words); } ?>
    <?php elseif ($kind === 'plan_changed'): ?>
      <div class="cc-bubble" role="status" data-cc-changed="<?= $h(implode(',', (array) ($reply['changed_lines'] ?? []))) ?>"><p dir="auto"><?= $h($reply['text'] ?? '') ?></p></div>
      <?php if ($cost !== ''): ?><span class="cc-cost">AI: <?= $h($cost) ?></span><?php endif ?>
    <?php elseif ($kind === 'proposal'): ?>
      <?php if (is_array($card ?? null)) { (static function (array $card, \Closure $h): void { $oob = ''; include __DIR__ . '/_proposal_card.tpl.php'; })($card, $h); } ?>
      <?php if ($cost !== ''): ?><span class="cc-cost">AI: <?= $h($cost) ?></span><?php endif ?>
    <?php elseif ($kind === 'ask'):
      // A change typed after a run asks first (SteerAsk), on the card a new search asks on (_question_card), in the message's
      // language: open, its answers post back here; answered, each question with what was answered; replaced, that line.
      $qs = (array) ($reply['questions'] ?? []);
      $aw = \App\Lib\Harvester\Service\QuestionCard::words((string) ($reply['lang'] ?? ''), count($qs), true);
      $given = (array) ($reply['answers'] ?? []);
      $gone = (string) ($reply['answered'] ?? '');
      $tid = 'cc-ask-' . $h($reply['id'] ?? '') . '-t';
    ?>
      <section class="plancard cc-askcard" aria-labelledby="<?= $tid ?>"<?= $aw['lang'] !== 'en' ? ' lang="' . $h($aw['lang']) . '"' : '' ?> data-cc-ask-card="<?= $h($reply['id'] ?? '') ?>">
        <div class="pc-head"><h3 id="<?= $tid ?>"><?= $h($aw['title']) ?></h3><?php if ($given === [] && $gone === ''): ?><p class="hint"><?= $h($aw['hint']) ?></p><?php endif ?></div>
        <?php if ($given !== []): ?>
        <dl class="pc-qa"><?php foreach ($qs as $qq): ?><div><dt dir="auto"><?= $h($qq['text']) ?></dt><dd dir="auto"><?= $h($given[$qq['id']] ?? $qq['options'][0]) ?></dd></div><?php endforeach ?></dl>
        <?php elseif ($gone !== ''): ?>
        <p class="cc-sys cc-answered" role="status"><span class="dot" aria-hidden="true"></span><span dir="auto"><?= $h($gone) ?></span></p>
        <?php else: (static function (array $qs, array $ask, string $answerUrl, string $target, array $typedMap, string $refusedHtml, \Closure $h): void { include __DIR__ . '/_question_card.tpl.php'; })(
            $qs, $aw, '/datasets/' . $id . '/assist/' . rawurlencode((string) ($reply['id'] ?? '')) . '/answer', 'closest .cc-x', [], '', $h); endif ?>
      </section>
      <?php if ($cost !== ''): ?><span class="cc-cost">AI: <?= $h($cost) ?></span><?php endif ?>
    <?php elseif ($kind === 'clarify'): ?>
      <div class="cc-card cc-ask" role="group" aria-label="<?= $h('A question: ' . ($reply['question'] ?? '')) ?>">
        <p class="cc-card-t" dir="auto"><?= $h($reply['question'] ?? '') ?></p>
        <div class="cc-opts"><?php foreach ((array) ($reply['options'] ?? []) as $o): ?><button class="btn ghost sm" type="button" data-cc-say="<?= $h($o) ?>" dir="auto"><?= $h($o) ?></button><?php endforeach ?></div>
      </div>
    <?php elseif ($kind === 'refused'): $reason = (string) ($reply['reason'] ?? 'policy'); ?>
      <div class="cc-bubble err" role="alert">
        <p dir="auto"><?= $h($reply['message'] ?? '') ?></p>
        <?php if ($reason === 'policy'): ?><p class="cc-links"><a href="/policy" target="_blank" rel="noopener"><?= $h(\App\Lib\Harvester\Policy\RefusalCopy::READ_POLICY_LINK) ?></a><?php if (($reply['review'] ?? '') !== ''): ?> <a href="<?= $h($reply['review']) ?>" target="_blank" rel="noopener"><?= $h(\App\Lib\Harvester\Policy\RefusalCopy::ASK_REVIEW_LINK) ?></a><?php endif ?></p>
        <?php elseif ($reason === 'funds'): ?><p class="cc-links"><a href="/credits">Add credits</a></p><?php endif ?>
      </div>
    <?php endif ?>
  </div>
  <?php endif ?>
</div>

<?php
/**
 * The questions asked before anything is searched or changed, one form: each its options, its best guess first and marked, and
 * an "Other" box for the person's own words; Continue sends what is answered (a question left unanswered keeps its best guess:
 * answers[id], other[id]) and "Use your best guesses" skips them all (best_guesses). While they are sent, the card takes no other
 * input (details.js, [data-pc-questions]). A new search's questions on its plan card (_plan_card), and those a change typed after
 * a run asks in the command center's feed (_cc_reply, SteerAsk).
 *
 * Vars: $qs (each {id, text, options}), $ask (QuestionCard::words), $answerUrl (where the answers post), $target (hx-target of the
 * answer: the state, or the exchange in the feed), $typedMap (the person's own words by question id, shown again after a refusal),
 * $refusedHtml (why the answers were not taken, RefusalCopy's; '' for none), $h (the escaper). Included in a scope of its own.
 */
$key = substr(md5($answerUrl), 0, 6);
?>
  <form class="pc-qs" method="post" action="<?= $h($answerUrl) ?>" hx-post="<?= $h($answerUrl) ?>" hx-target="<?= $h($target) ?>" hx-swap="outerHTML" data-pc-questions>
    <?php foreach ($qs as $i => $qq): $qn = 'pc-qq-' . $key . '-' . $i; $typedHere = is_string($typedMap[$qq['id']] ?? null) ? $typedMap[$qq['id']] : ''; ?>
    <fieldset class="pc-qq" data-pc-q>
      <legend id="<?= $qn ?>-t"><span class="pc-qmark" aria-hidden="true"><?= $i + 1 ?></span><b dir="auto"><?= $h($qq['text']) ?></b></legend>
      <div class="pc-q-opts">
        <?php foreach ($qq['options'] as $j => $opt): ?>
        <label class="pc-opt"><input type="radio" name="answers[<?= $h($qq['id']) ?>]" value="<?= $h($opt) ?>"><span dir="auto"><?= $h($opt) ?></span><?php if ($j === 0): ?><span class="pc-best"><?= $h($ask['best']) ?></span><?php endif ?></label>
        <?php endforeach ?>
        <label class="pc-opt pc-own"><span class="pc-own-k"><?= $h($ask['other']) ?></span><input type="text" name="other[<?= $h($qq['id']) ?>]" maxlength="200" dir="auto" placeholder="<?= $h($ask['own']) ?>" autocomplete="off" value="<?= $h($typedHere) ?>"<?= $typedHere !== '' && $refusedHtml !== '' ? ' aria-invalid="true"' : '' ?>></label>
      </div>
    </fieldset>
    <?php endforeach ?>
    <?= $refusedHtml /* why the answers were not taken: RefusalCopy */ ?>
    <div class="pc-qs-go">
      <button class="btn ghost" type="submit" name="best_guesses" value="1" data-busy="<?= $h($ask['busy']) ?>" data-pc-guesses><?= $h($ask['guesses']) ?></button>
      <button class="btn primary" type="submit" data-busy="<?= $h($ask['busy']) ?>" data-pc-continue><?= $h($ask['send']) ?></button>
    </div>
  </form>

<?php
/**
 * Ask for a review of a refusal (hosted; spec 4.6): the refused check's id, an optional note, and one
 * primary action. After sending, what happens next. Vars: $review (check, known, note, sent, error, csrf).
 */
$r = (array) ($review ?? []);
$h = fn($v): string => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
?>
<div class="view policy-review" data-screen="policy-review">
  <section class="card" aria-labelledby="review-title">
    <h1 id="review-title">Ask for a review</h1>
    <?php if (!empty($r['sent'])): ?>
      <p class="msg ok" role="status">Thanks. A person will look at this request and answer by email within two working days.</p>
      <p><a href="/">Back to your searches</a></p>
    <?php elseif (empty($r['known'])): ?>
      <?php if (($r['error'] ?? '') !== ''): ?><p class="msg err" role="alert"><?= $h($r['error']) ?></p><?php endif ?>
      <p>We couldn't find that refusal on your account. Open the review link shown with the refusal.</p>
      <p><a href="/policy">Read the usage policy</a></p>
    <?php else: ?>
      <p>If you think we got this wrong, tell us why. A person will look at the request and answer by email within two working days.</p>
      <?php if (($r['error'] ?? '') !== ''): ?><p class="msg err" role="alert"><?= $h($r['error']) ?></p><?php endif ?>
      <form class="sform" method="post" action="/policy/review">
        <input type="hidden" name="_csrf" value="<?= $h($r['csrf'] ?? '') ?>">
        <input type="hidden" name="request" value="<?= $h($r['check'] ?? '') ?>">
        <p class="hint">Request <?= $h($r['check'] ?? '') ?></p>
        <label class="field"><span>Note (optional)</span>
          <textarea name="note" rows="4" maxlength="500" dir="auto"><?= $h($r['note'] ?? '') ?></textarea>
        </label>
        <div class="factions">
          <button class="btn primary" type="submit" data-busy="Sending…">Ask for a review</button>
          <a class="textbtn" href="/policy">Read the usage policy</a>
        </div>
      </form>
    <?php endif ?>
  </section>
</div>

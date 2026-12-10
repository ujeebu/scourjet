<?php
/**
 * "Apply this change": a change saved while a pass runs asks how to apply it (ApplyChange). The
 * server answers the save with this instead of saving (HX-Retarget #sj-apply); sj.js opens it and,
 * on Apply, submits the form the person saved again with their choice (apply=next|existing|restart).
 * Cancel saves nothing. Choosing Stop and start over turns Apply into that danger button, its
 * warning (what Start over deletes and costs) under the option; pressing it asks once more, with
 * Start over's confirm (data-danger-confirm: the rows it deletes), before anything is sent.
 *
 * Vars: $options (ApplyChange::options), $passN (the run in progress, by its number on screen).
 */
$h = static fn($v): string => htmlspecialchars((string) $v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
?>
<div class="modal-wrap apply-wrap" data-apply-wrap>
  <form class="modal card apply" role="dialog" aria-modal="true" aria-labelledby="apply-title" aria-describedby="apply-sub" data-apply-form>
    <h3 id="apply-title">Apply this change</h3>
    <p class="hint" id="apply-sub">Run <?= (int) $passN ?> is running. When should your change apply?</p>
    <fieldset class="apply-opts">
      <legend class="sr-only">When it applies</legend>
      <?php foreach ($options as $i => $o): ?>
      <label class="apply-opt<?= $o['danger'] ? ' danger' : '' ?>">
        <input type="radio" name="apply" value="<?= $h($o['value']) ?>"<?= $i === 0 ? ' checked' : '' ?><?= $o['danger'] ? ' data-danger data-danger-confirm="' . $h($o['confirm'] ?? '') . '"' : '' ?>>
        <span><b><?= $h($o['label']) ?></b><?= $i === 0 ? ' <small class="dflt">Default</small>' : '' ?><span class="line"><?= $h($o['line']) ?></span></span>
      </label>
      <?php endforeach ?>
    </fieldset>
    <div class="actions end">
      <button type="button" class="btn ghost" data-apply-cancel>Cancel</button>
      <button type="submit" class="btn primary" data-apply-ok data-label="Apply" data-label-danger="Stop and start over">Apply</button>
    </div>
  </form>
</div>

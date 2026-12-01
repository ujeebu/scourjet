<?php
/** Self-hosted sign-in: the one admin's password. Vars ($vv): next, msg ([level, text] or null), csrf. */
extract((array) ($vv ?? []));
$h = static fn($v): string => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
$roles = ['err' => 'alert', 'warn' => 'alert', 'info' => 'status', 'ok' => 'status'];
?>
<section class="lauth-card" aria-labelledby="signin-title">
  <h1 id="signin-title">Sign in to ScourJet</h1>
  <?php if (is_array($msg ?? null)): ?><p class="msg <?= $h($msg[0]) ?>" role="<?= $roles[$msg[0]] ?? 'status' ?>"><?= $h($msg[1]) ?></p><?php endif ?>
  <form method="post" action="/login">
    <input type="hidden" name="_csrf" value="<?= $h($csrf) ?>">
    <?php if (($next ?? '') !== ''): ?><input type="hidden" name="next" value="<?= $h($next) ?>"><?php endif ?>
    <input type="text" name="username" value="admin" autocomplete="username" hidden>
    <label class="field"><span>Password</span>
      <input type="password" name="password" autocomplete="current-password" required autofocus>
    </label>
    <button class="btn wide" type="submit" data-busy="Signing in…">Sign in</button>
  </form>
  <p class="hint">Forgot it? On this machine, in the install folder, <code>docker compose exec app scourjet password</code> sets a new one.</p>
</section>

<?php
/** Setup, step 1 of 3: the one local admin's password. Vars ($vv): errors (field => sentence), csrf. */
extract((array) ($vv ?? []));
$h = static fn($v): string => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
$err = static fn(string $k): string => isset($errors[$k]) ? '<span class="msg err field" role="alert" id="err-' . $k . '">' . $h($errors[$k]) . '</span>' : '';
$inv = static fn(string $k): string => isset($errors[$k]) ? ' aria-invalid="true" aria-describedby="err-' . $k . '"' : '';
?>
<section class="lauth-card" aria-labelledby="pw-title">
  <p class="step">Step 1 of 3</p>
  <h1 id="pw-title">Choose the admin password</h1>
  <p class="lead">One admin signs in to this ScourJet. Use 12 characters or more.</p>
  <form method="post" action="/setup/password">
    <input type="hidden" name="_csrf" value="<?= $h($csrf) ?>">
    <input type="text" name="username" value="admin" autocomplete="username" hidden>
    <label class="field"><span>Password</span>
      <input type="password" name="password" autocomplete="new-password" minlength="12" required<?= $inv('password') ?>>
      <?= $err('password') ?>
    </label>
    <label class="field"><span>Password again</span>
      <input type="password" name="password_again" autocomplete="new-password" minlength="12" required<?= $inv('password_again') ?>>
      <?= $err('password_again') ?>
    </label>
    <button class="btn wide" type="submit" data-busy="Saving…">Save password</button>
  </form>
  <p class="hint">Lost it later? On this machine, in the install folder, <code>docker compose exec app scourjet password</code> sets a new one.</p>
</section>

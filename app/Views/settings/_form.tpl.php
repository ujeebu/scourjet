<?php
/**
 * Settings form partial (#sj-settings-form) — the per-tab form, rendered inline
 * by index.tpl.php and re-rendered by SettingsController on HTMX submit (so a
 * save swaps in place, no full reload). Shows inline validation errors.
 *
 * Vars: $tab, $settings, $isCommunity, $errors (field=>message), $values (resubmitted non-secret values), and self-hosted
 *       the routing's (SettingsController::routingVars: $routing, $gaps, $missing, $problems).
 */
$tab              = $tab ?? 'providers';
$settings         = $settings ?? [];
$errors           = $errors ?? [];
$values           = $values ?? [];
$h   = fn($v): string => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
$llm = $settings['llm'] ?? [];
// resubmitted value (on error re-render) falls back to stored value
$v   = fn(string $k, $d = '') => $h($values[$k] ?? $d);

$err = fn(string $k): string => isset($errors[$k]) ? '<span class="msg err field" role="alert">' . htmlspecialchars((string) $errors[$k], ENT_QUOTES, 'UTF-8') . '</span>' : '';
$inv = fn(string $k): string => isset($errors[$k]) ? ' aria-invalid="true"' : '';
$hx  = 'hx-target="#sj-settings-form" hx-swap="outerHTML"';
?>
<div id="sj-settings-form" class="sstack">
<?php if ($tab === 'providers' && isset($routing)):
  include APP_VIEW_PATH . SEP . 'settings' . SEP . '_connections.tpl.php';
elseif ($tab === 'routing' && isset($routing)):
  include APP_VIEW_PATH . SEP . 'settings' . SEP . '_routing.tpl.php';
elseif ($tab === 'sources' && isset($dataSources)):
  include APP_VIEW_PATH . SEP . 'settings' . SEP . '_sources.tpl.php';
elseif ($tab === 'llm'):
  $llm = $settings['llm'] ?? [];
?>
  <form class="card panel sform" method="post" action="/settings/llm" hx-post="/settings/llm" <?= $hx ?>>
    <h3>AI limit</h3>
    <?php if (($cpNote = \App\Lib\Harvester\Policy\PolicyCheck::offNote()) !== ''): /* self-hosted on another AI: the content check is off */ ?>
      <p class="msg warn" role="status"><?= $h($cpNote) ?></p>
    <?php endif ?>
    <div class="field">
      <span>Monthly AI limit</span>
      <p class="hint">Blocks new runs once this month's AI spend reaches it. 0 = off. Calls at rates ScourJet does not know (an OpenAI-compatible endpoint with no rates set) are capped by tokens instead, each run. The AI's providers and models are in <a href="/settings?tab=routing">Routing</a>.</p>
      <div class="money">
        <span aria-hidden="true">$</span>
        <input type="number" name="budget_monthly_usd" min="0" step="0.01" inputmode="decimal" aria-label="Monthly AI limit in dollars" value="<?= $h(isset($values['budget_monthly_usd']) ? (string) $values['budget_monthly_usd'] : \App\Lib\Account\Dollars::field((float) ($llm['budget_monthly_usd'] ?? 0))) ?>"<?= $inv('budget_monthly_usd') ?>>
        <span class="hint">/ month &middot; 0 = no limit</span>
      </div>
      <?= $err('budget_monthly_usd') ?>
    </div>
    <div><button type="submit" class="btn" data-busy="Saving…">Save</button></div>
  </form>

<?php elseif ($tab === 'password'):
  // Self-hosted behind its gate: the one admin's password (LocalAccessController::changePassword, a plain form: it ends
  // every session and signs this browser in again). ?saved=password or ?pw=<why> say how the last change went.
  $pwMsg = match ((string) ($_GET['pw'] ?? '')) {
    'wrong' => ['err', 'The current password is not right.'],
    'too_short' => ['err', 'Use ' . \App\Lib\Local\SetupState::MIN_PASSWORD . ' characters or more.'],
    'too_long' => ['err', 'Use ' . number_format(\App\Lib\Local\SetupState::MAX_PASSWORD) . ' characters or fewer.'],
    'differ' => ['err', 'The two new passwords are not the same.'],
    'slow' => ['err', 'Too many tries. Wait a quarter of an hour, then try again.'],
    'failed' => ['err', "The password could not be saved. Try again."],
    default => ($_GET['saved'] ?? '') === 'password' ? ['ok', 'Password changed. Every other browser is signed out.'] : null,
  };
?>
  <form class="card panel sform wide" method="post" action="/settings/password">
    <h3>Change the admin password</h3>
    <?php if ($pwMsg !== null): ?><p class="msg <?= $h($pwMsg[0]) ?>" role="<?= $pwMsg[0] === 'ok' ? 'status' : 'alert' ?>"><?= $h($pwMsg[1]) ?></p><?php endif ?>
    <input type="hidden" name="_csrf" value="<?= $h(\App\Lib\Local\LocalSession::csrf()) ?>">
    <input type="text" name="username" value="admin" autocomplete="username" hidden>
    <label class="field"><span>Current password</span><input type="password" name="current" autocomplete="current-password" required readonly data-fill-on-tap></label>
    <label class="field"><span>New password</span><input type="password" name="password" autocomplete="new-password" minlength="12" required readonly data-fill-on-tap></label>
    <label class="field"><span>New password again</span><input type="password" name="password_again" autocomplete="new-password" minlength="12" required readonly data-fill-on-tap></label>
    <p class="hint">12 characters or more. Every other browser signed in is signed out.</p>
    <div class="actions"><button class="btn" type="submit" data-busy="Saving…">Change password</button></div>
  </form>

<?php elseif ($tab === 'data'):
  // Self-hosted behind its gate: where this install keeps what it holds (read-only; no form).
  $store = \App\Lib\Local\LocalConfig::storage();
  $n = count(glob($store . '/datasets/*.json') ?: []);
  $places = [
    ['Searches', 'datasets/', number_format($n) . ($n === 1 ? ' search' : ' searches')],
    ['Rows, runs, plans and their log', 'rows/, runs/, plans/, events/', ''],
    ['Costs', 'cost/', ''],
    ['Settings and provider keys', 'settings/', 'Only this install\'s account can read it'],
    ['Sign-in and setup state', 'meta/', 'The password is kept only as a hash'],
  ];
?>
  <div class="card panel sform wide">
    <h3>Where your data lives</h3>
    <p class="hint">Everything stays on this machine, in one folder. A backup of it holds your keys: keep it as a secret.</p>
    <dl class="ldata">
      <div><dt>The folder</dt><dd><code><?= $h($store) ?></code></dd></div>
      <?php foreach ($places as [$what, $where, $note]): ?>
        <div><dt><?= $h($what) ?></dt><dd><code><?= $h($where) ?></code><?php if ($note !== ''): ?> <span class="hint"><?= $h($note) ?></span><?php endif ?></dd></div>
      <?php endforeach ?>
    </dl>
    <p class="hint"><a href="/privacy">What leaves this machine</a></p>
  </div>

<?php else: ?>
  <?php
    $events = ['run_complete' => 'Search finished', 'needs_decision' => 'Needs your decision', 'run_failed' => 'Search failed', 'cap_halt' => 'Budget cap reached', 'plateau' => 'Plateau detected'];
    $emailOffered = $emailOffered ?? true;
    $channels = $emailOffered ? ['email' => 'Email', 'slack' => 'Slack'] : ['slack' => 'Slack or webhook'];
    $cfg = $settings['notifications']['events'] ?? [];
  ?>
  <form class="sform wide setrow" method="post" action="/settings/notifications" hx-post="/settings/notifications" <?= $hx ?>>
    <div class="sdesc">
      <h3>Per-event routing</h3>
      <p class="hint">Every event also shows in the bell, with a pop-up on any ScourJet page you have open. Choose where else it goes.</p>
    </div>
    <div class="sbody">
    <div class="card panel flush">
      <div class="evgrid<?= $emailOffered ? ' two' : ' one' ?> head">
        <div>Event</div><?php foreach ($channels as $clabel): ?><div class="c"><?= $h($clabel) ?></div><?php endforeach ?>
      </div>
      <?php foreach ($events as $ek => $elabel): ?>
        <div class="evgrid<?= $emailOffered ? ' two' : ' one' ?>">
          <div><?= $h($elabel) ?></div>
          <?php foreach ($channels as $ck => $clabel): $checked = in_array($ck, $cfg[$ek] ?? [], true); ?>
            <label class="c"><input type="checkbox" name="events[<?= $h($ek) ?>][<?= $h($ck) ?>]" value="1" <?= $checked ? 'checked' : '' ?> aria-label="<?= $h($elabel . ': ' . $clabel) ?>"></label>
          <?php endforeach ?>
        </div>
      <?php endforeach ?>
    </div>
    <div class="card panel sform">
      <?php if ($emailOffered): ?>
      <label class="field">
        <span>Notification email</span>
        <input name="email" type="text" value="<?= $v('email', $settings['notifications']['email'] ?? '') ?>" placeholder="you@example.com"<?= $inv('email') ?>>
        <?= $err('email') ?>
      </label>
      <?php else: ?>
      <p class="hint">Email alerts are not available yet. A Slack or webhook address gets each event as a message.</p>
      <?php endif ?>
      <label class="field">
        <span>Webhook / Slack URL</span>
        <input name="webhook" type="text" value="<?= $v('webhook', $settings['notifications']['webhook'] ?? '') ?>" placeholder="https://hooks.slack.com/services/..."<?= $inv('webhook') ?>>
        <?= $err('webhook') ?>
      </label>
    </div>
    <div><button type="submit" class="btn primary" data-busy="Saving…">Save notifications</button></div>
    </div>
  </form>

  <form class="sform wide setrow" id="search-start" method="post" action="/settings/search" hx-post="/settings/search" <?= $hx ?>>
    <div class="sdesc">
      <h3>Starting a search</h3>
      <p class="hint">A new search, Find more, Retry and Start over first show the plan: what the search will look for and what it is expected to cost. You press Proceed to start it.</p>
    </div>
    <div class="sbody">
    <label class="check"><input type="checkbox" name="start_right_away" value="1"<?= !empty($settings['search']['start_right_away']) ? ' checked' : '' ?>> Start right away when the first run is expected to cost less than the search's "Ask me past" limit. Above it, the plan is always shown.</label>
    <div><button type="submit" class="btn ghost" data-busy="Saving…">Save</button></div>
    </div>
  </form>

  <form class="sform wide setrow" id="export-sources" method="post" action="/settings/export" hx-post="/settings/export" <?= $hx ?>>
    <div class="sdesc">
      <h3>Exports</h3>
      <p class="hint">Each exported row names as its source the page that holds most of its values. Each value's own page is always in the cell bar.</p>
    </div>
    <div class="sbody">
    <label class="check"><input type="checkbox" name="value_sources" value="1"<?= !empty($settings['export']['value_sources']) ? ' checked' : '' ?>> Add each value's own page to exports, as a column after the row's source (name_source, phone_source…).</label>
    <div><button type="submit" class="btn ghost" data-busy="Saving…">Save</button></div>
    </div>
  </form>

  <?php if ($isCommunity ?? true):
    $mail = (array) ($settings['mail'] ?? []);
    $mv = fn(string $k) => $v($k, $mail[$k] ?? '');
    $secure = (string) ($values['secure'] ?? ($mail['secure'] ?? ''));
    $secure = $secure === 'tls' || $secure === '' ? 'starttls' : $secure;   // the older "tls" was STARTTLS
    $mailPassSaved = $mailPassSaved ?? false;
    $mailTest = $mailTest ?? null;
  ?>
  <form class="sform wide setrow" id="email-delivery" method="post" action="/settings/mail" hx-post="/settings/mail" <?= $hx ?>>
    <div class="sdesc">
      <h3>Email delivery</h3>
      <p class="hint">The SMTP server ScourJet sends notification emails through. Leave it empty to use the server's own mail settings.</p>
    </div>
    <div class="sbody">
    <div class="card panel sform">
      <div class="frow">
        <label class="field grow">
          <span>SMTP host</span>
          <input name="host" type="text" value="<?= $mv('host') ?>" placeholder="smtp.example.com" autocomplete="off"<?= $inv('host') ?>>
          <?= $err('host') ?>
        </label>
        <label class="field port">
          <span>Port</span>
          <input name="port" type="text" inputmode="numeric" value="<?= $mv('port') ?>" placeholder="587"<?= $inv('port') ?>>
          <?= $err('port') ?>
        </label>
        <label class="field enc">
          <span>Encryption</span>
          <select name="secure">
            <?php foreach (['none' => 'None', 'starttls' => 'STARTTLS', 'ssl' => 'TLS'] as $sk => $sl): ?>
              <option value="<?= $h($sk) ?>"<?= $secure === $sk ? ' selected' : '' ?>><?= $h($sl) ?></option>
            <?php endforeach ?>
          </select>
        </label>
      </div>
      <div class="frow">
        <label class="field grow">
          <span>Username</span>
          <input name="user" type="text" value="<?= $mv('user') ?>" autocomplete="off">
        </label>
        <div class="field grow">
          <span id="mail-pass-label">Password</span>
          <?php if ($mailPassSaved): ?>
            <details class="passrep">
              <summary><span class="st done">Saved</span> <span class="textbtn">Replace</span></summary>
              <input name="pass" type="password" aria-labelledby="mail-pass-label" placeholder="new password" autocomplete="new-password">
            </details>
          <?php else: ?>
            <input name="pass" type="password" aria-labelledby="mail-pass-label" autocomplete="new-password">
          <?php endif ?>
        </div>
      </div>
      <div class="frow">
        <label class="field grow">
          <span>From name</span>
          <input name="from_name" type="text" value="<?= $mv('from_name') ?>" placeholder="ScourJet">
        </label>
        <label class="field grow">
          <span>From address</span>
          <input name="from" type="text" value="<?= $mv('from') ?>" placeholder="alerts@example.com"<?= $inv('from') ?>>
          <?= $err('from') ?>
        </label>
      </div>
    </div>
    <div class="actions">
      <button type="submit" class="btn" data-busy="Saving…">Save email delivery</button>
    </div>
    <div class="card panel sform">
      <label class="field">
        <span>Send a test email to</span>
        <input name="test_to" type="text" value="<?= $v('test_to', '') ?>" placeholder="<?= $h(($settings['notifications']['email'] ?? '') ?: 'you@example.com') ?>"<?= $inv('test_to') ?>>
        <?= $err('test_to') ?>
      </label>
      <div class="actions">
        <button type="submit" class="btn ghost" formaction="/settings/mail/test" hx-post="/settings/mail/test" <?= $hx ?> data-busy="Sending…">Send test email</button>
        <span class="hint">Uses the settings above, saved or not. Empty: goes to the notification email.</span>
      </div>
      <?php if ($mailTest !== null): ?>
        <?php if ($mailTest['ok']): ?>
          <p class="msg ok" role="status"><?= $h($mailTest['msg']) ?></p>
        <?php else: ?>
          <p class="msg err" role="alert"><?= $h($mailTest['msg']) ?></p>
        <?php endif ?>
      <?php endif ?>
    </div>
    </div>
  </form>
  <?php endif ?>
<?php endif ?>
</div>

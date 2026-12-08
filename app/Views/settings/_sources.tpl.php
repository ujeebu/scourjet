<?php
/**
 * Settings, Data sources (self-hosted; Settings\DataSourceSettings, docs/self-hosted/data-sources.md): every data API this
 * install ships, by name, each with its switch, its record kind in one line, its terms in plain words (opening on their
 * storage rules and a link to the terms themselves), and, for one that takes a key, its key (never shown back: its last
 * four characters, or the variable it is read from). A keyless API is on by default; one that needs a key once its key is
 * set (its switch waits for it). A search
 * box narrows the list as it grows. One form (POST /settings/sources). Included by _form.tpl.php (shares $h, $err, $inv,
 * $hx, $errors, $values). Vars: $dataSources (DataSourceSettings).
 */
use App\Lib\Engine\DataApi\DataApis;

$apis = array_values(DataApis::installed()->all());
usort($apis, static fn($a, $b): int => strcasecmp($a->name(), $b->name()) ?: strcmp($a->id(), $b->id()));
$posted = isset($values['shown']);
$isOn = static fn($api): bool => $posted ? in_array($api->id(), (array) ($values['on'] ?? []), true) : $dataSources->on($api);
$onCount = count(array_filter($apis, $isOn));
?>
  <form class="card panel sform wide srcs" method="post" action="/settings/sources" hx-post="/settings/sources" <?= $hx ?>>
    <div class="ph tight"><h3>Data sources</h3><span class="hint n" id="ds-count"><?= $h($onCount . ' of ' . count($apis) . ' on') ?></span></div>
    <p class="hint">Data APIs give a search structured records with no page to read. The planner is offered only the ones on here. Respecting each source's terms is up to you on your own install.</p>
    <div class="srcs-find">
      <label class="sr-only" for="ds-find">Find a source</label>
      <input id="ds-find" type="search" placeholder="Find a source by name or what it holds" autocomplete="off" spellcheck="false" aria-controls="ds-list">
    </div>
    <ul class="srcs-list" id="ds-list">
      <?php foreach ($apis as $api):
          $id = $api->id();
          $keyed = $api->keyEnv() !== '';
          $keySource = $dataSources->keySource($api);
          $needsKey = $api->keyRequired() && $keySource === '';
          $kind = rtrim($api->recordKind(), '.');
          $terms = $api->terms();
          $docs = $terms->docs()[0] ?? $api->docs();
          $find = mb_strtolower($api->name() . ' ' . $api->title() . ' ' . $kind . ' ' . $id);
      ?>
      <li class="srcs-row" data-find="<?= $h($find) ?>">
        <input type="hidden" name="shown[]" value="<?= $h($id) ?>">
        <div class="srcs-head">
          <label class="srcs-sw">
            <input type="checkbox" name="on[]" value="<?= $h($id) ?>"<?= $isOn($api) && !$needsKey ? ' checked' : '' ?><?= $needsKey ? ' disabled' : '' ?> aria-describedby="ds-kind-<?= $h($id) ?>">
            <b><?= $h($api->name()) ?></b>
          </label>
          <?php if ($needsKey): ?><span class="tag mute">Needs its key</span><?php endif ?>
        </div>
        <p class="srcs-kind" id="ds-kind-<?= $h($id) ?>" title="<?= $h(ucfirst($kind)) ?>"><?= $h(ucfirst($kind)) ?></p>
        <?php if ($terms->storage() !== '' || $docs !== '' || $api->keyAbout() !== ''): ?>
        <details class="srcs-terms">
          <summary><?= $h(implode(' · ', $terms->plain())) ?></summary>
          <?php if ($terms->storage() !== ''): ?><p><?= $h($terms->storage()) ?></p><?php endif ?>
          <?php if ($api->keyAbout() !== ''): ?><p><?= $h('Its key: ' . $api->keyAbout() . '.') ?></p><?php endif ?>
          <?php if ($docs !== ''): ?><p><a class="btnlink" href="<?= $h($docs) ?>" rel="noopener noreferrer" target="_blank">Its terms</a></p><?php endif ?>
        </details>
        <?php else: ?>
        <p class="srcs-terms"><?= $h(implode(' · ', $terms->plain())) ?></p>
        <?php endif ?>
        <?php if ($keyed): ?>
        <div class="srcs-key">
          <label class="field"><span><?= $api->keyRequired() ? 'Key' : 'Key (optional)' ?></span>
            <input type="text" class="secret" autocomplete="off" autocapitalize="off" spellcheck="false" data-1p-ignore data-lpignore="true" data-bwignore data-form-type="other" name="key[<?= $h($id) ?>]"
              placeholder="<?= $keySource === 'settings' ? $h('Saved ' . $dataSources->keyPreview($api) . ': paste a new one to change it') : 'Paste the key' ?>"<?= $inv('key.' . $id) ?>>
            <?= $err('key.' . $id) ?>
          </label>
          <p class="hint"><?= $keySource === 'env' ? $h('Read from ' . $api->keyEnv() . '.') : $h('Or set ' . $api->keyEnv() . ' in the environment.') ?></p>
          <?php if ($keySource === 'settings'): ?>
          <label class="chk"><input type="checkbox" name="clear[]" value="<?= $h($id) ?>"> Remove the saved key</label>
          <?php endif ?>
        </div>
        <?php endif ?>
      </li>
      <?php endforeach ?>
    </ul>
    <p class="empty-p" id="ds-none" hidden>No source matches.</p>
    <div><button type="submit" class="btn" data-busy="Saving…">Save data sources</button></div>
    <script>
    // The list narrowed to the sources whose name or kind holds every word typed (without JavaScript, all of them).
    (function () {
      var box = document.getElementById('ds-find');
      if (!box || box.dataset.wired) return;
      box.dataset.wired = '1';
      var rows = document.querySelectorAll('#ds-list .srcs-row'), none = document.getElementById('ds-none');
      box.addEventListener('input', function () {
        var words = box.value.toLowerCase().split(/\s+/).filter(Boolean), shown = 0;
        rows.forEach(function (r) {
          var hit = words.every(function (w) { return r.dataset.find.indexOf(w) >= 0; });
          r.hidden = !hit;
          if (hit) shown++;
        });
        none.hidden = shown > 0;
      });
    })();
    </script>
  </form>

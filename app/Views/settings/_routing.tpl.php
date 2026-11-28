<?php
/**
 * Settings, Routing: the six roles (Adapters::ROLES), each an ordered list of the connections that can hold it (only those:
 * Adapters::serves), tried in that order, the chosen one's icon beside each choice (ProviderIcons); the AI roles each with
 * the model it asks. A role with nothing says what the
 * install then does (Routing::gaps). One form (POST /settings/roles). Included by _form.tpl.php (shares $h, $hx).
 * Vars: $routing (Routing), $gaps, $modelOptions (the model lists ScourJet keeps: ModelCatalog, the cache only).
 */
use App\Lib\Settings\{Adapters, ProviderIcons};

$conns = $routing->connections();
$slots = 3;   // up to three a role: the first is used, the next ones when it fails
$gapOf = [
    'serp' => \App\Lib\Settings\Routing::NO_SEARCH, 'js_page' => \App\Lib\Settings\Routing::NO_JS, 'crawl' => \App\Lib\Settings\Routing::NO_CRAWL,
    'page' => \App\Lib\Settings\Routing::NEEDS_PAGES, 'planner' => 'No AI planner: searches cannot be planned.', 'reader' => 'No AI reader: pages cannot be read into rows.',
];
?>
  <form class="card panel sform wide" method="post" action="/settings/roles" hx-post="/settings/roles" <?= $hx ?> id="sj-roles-form">
    <div class="ph tight"><h3>Routing</h3></div>
    <p class="hint">Each role tries its connections in this order: the first one, then the next when it fails (a refused key, a provider error, no answer in time). A request a provider calls invalid, and a page robots.txt keeps out, are never sent to another. An AI role that starts on a model of your own machine never moves on to a cloud one.</p>
    <?php if ($conns === []): ?>
      <p class="msg warn" role="status">Add a connection first, in <a href="/settings?tab=providers">Providers</a>.</p>
    <?php endif ?>
    <?php foreach (Adapters::ROLES as $role):
        $isAi = in_array($role, Adapters::AI_ROLES, true);
        $current = $isAi ? $routing->aiRole($role) : array_map(static fn(string $id): array => ['connection' => $id, 'model' => ''], $routing->role($role));
        $choices = array_filter($conns, static fn($c): bool => Adapters::serves($c->adapter, $role));
        $types = $role === 'serp' ? $routing->searchTypes() : [];
    ?>
      <fieldset class="fset rolerow" id="role-<?= $h($role) ?>">
        <legend><?= $h(Adapters::roleLabel($role)) ?></legend>
        <?php if ($current === []): ?><p class="msg warn bare" role="status"><?= $h($gapOf[$role]) ?></p><?php endif ?>
        <?php if ($role === 'serp' && $current !== []):
            $missingTypes = array_values(array_filter($gaps, static fn(string $k): bool => str_starts_with($k, 'serp_'), ARRAY_FILTER_USE_KEY)); ?>
          <p class="hint">Search types: <?= $h(implode(', ', array_map(static fn(string $t): string => $t === 'search' ? 'web' : $t, $types))) ?><?php foreach ($missingTypes as $g): ?> <span class="tag mute"><?= $h($g) ?></span><?php endforeach ?></p>
        <?php endif ?>
        <?php if ($choices === []): ?>
          <p class="hint">Served by <?= implode(', ', array_map(static fn(string $a): string => '<span class="pname">' . ProviderIcons::svg($a) . $h(Adapters::label($a)) . '</span>', array_values(array_filter(Adapters::names(), static fn(string $a): bool => Adapters::serves($a, $role))))) ?>: add a connection in <a href="/settings?tab=providers">Providers</a>.</p>
        <?php else: for ($i = 0; $i < $slots; $i++): $cur = $current[$i] ?? ['connection' => '', 'model' => '']; ?>
          <div class="roleslot">
            <label class="sr-only" for="role-<?= $h($role) ?>-<?= $i ?>"><?= $h(Adapters::roleLabel($role)) ?>, choice <?= $i + 1 ?></label>
            <span class="n"><?= $i + 1 ?></span>
            <span class="pick-ic"><?php foreach ($choices as $c): ?><span data-conn="<?= $h($c->id) ?>"<?= $cur['connection'] === $c->id ? '' : ' hidden' ?>><?= ProviderIcons::svg($c->adapter, $c->baseUrl) ?></span><?php endforeach ?></span>
            <select name="roles[<?= $h($role) ?>][]" id="role-<?= $h($role) ?>-<?= $i ?>">
              <option value="">(none)</option>
              <?php foreach ($choices as $c): ?><option value="<?= $h($c->id) ?>"<?= $cur['connection'] === $c->id ? ' selected' : '' ?>><?= $h($c->label) ?><?= strcasecmp($c->id, $c->label) !== 0 ? ' (' . $h($c->id) . ')' : '' ?></option><?php endforeach ?>
            </select>
            <?php if ($isAi): ?>
              <label class="sr-only" for="model-<?= $h($role) ?>-<?= $i ?>">Model</label>
              <input name="models[<?= $h($role) ?>][]" id="model-<?= $h($role) ?>-<?= $i ?>" value="<?= $h($cur['model']) ?>" placeholder="its model: empty for the connection's own" autocomplete="off" list="sj-models">
            <?php endif ?>
          </div>
        <?php endfor; endif ?>
      </fieldset>
    <?php endforeach ?>
    <datalist id="sj-models">
      <?php foreach (array_unique([...($modelOptions['hosted'] ?? []), ...($modelOptions['local'] ?? [])]) as $m): ?><option value="<?= $h($m) ?>"></option><?php endforeach ?>
    </datalist>
    <div><button type="submit" class="btn" data-busy="Saving…">Save routing</button></div>
    <script>
    // Each choice's icon follows the connection chosen (none for "(none)").
    (function () {
      var form = document.getElementById('sj-roles-form');
      if (!form || form.dataset.wired) return;
      form.dataset.wired = '1';
      form.addEventListener('change', function (e) {
        var slot = e.target.closest('.roleslot');
        if (!slot || e.target.tagName !== 'SELECT') return;
        slot.querySelectorAll('.pick-ic [data-conn]').forEach(function (el) { el.hidden = el.getAttribute('data-conn') !== e.target.value; });
      });
    })();
    </script>
  </form>

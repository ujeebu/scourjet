<?php
/**
 * Settings, Providers: the install's connections (Settings\Routing, Connection), one row each (its provider and its icon:
 * ProviderIcons, also beside the provider choice, its key as a
 * preview or the environment variable that holds it, its address, its models), with its check (on click; the button says
 * whether it is free or uses a credit: Adapters::check) and Remove; what a search lacks and the gaps of the routing, in plain
 * words; and one form to add a connection. Included by _form.tpl.php (shares $h, $err, $inv, $hx, $errors, $values).
 * Vars: $routing (Routing), $gaps, $missing, $problems, $modelOptions (ModelCatalog's lists, the cache only).
 */
use App\Lib\Settings\{Adapters, ProviderIcons};

$conns = $routing->connections();
$v = static fn(string $k, string $d = ''): string => (string) ($values[$k] ?? $d);
$adapter = $v('adapter', 'ujeebu');
$checkWords = static fn(string $a): string => match (Adapters::check($a)['cost']) {
    'free' => 'Check (free)', 'credits' => 'Check (uses one credit)', default => '',
};
?>
  <?php if ($missing !== []): ?>
    <div class="msg err" role="alert"><b>New searches cannot start yet.</b> <?= $h(implode(' ', $missing)) ?></div>
  <?php endif ?>
  <?php if ($gaps !== [] && $conns !== []): ?>
    <div class="gapline" aria-label="What this install cannot do">
      <?php foreach ($gaps as $g): ?><span class="tag mute"><?= $h($g) ?></span><?php endforeach ?>
    </div>
  <?php endif ?>
  <?php foreach ($problems as $p): ?><p class="msg warn" role="status"><?= $h($p) ?></p><?php endforeach ?>

  <div class="card panel">
    <div class="ph"><h3>Connections</h3></div>
    <?php if ($conns === []): ?>
      <p class="hint">No provider yet. Add one below: a Ujeebu key covers web search, pages, JavaScript pages and crawls; Anthropic, OpenAI or an OpenAI-compatible endpoint is the AI.</p>
    <?php else: ?>
    <div class="ptable conns head"><div>Connection</div><div class="keycol">Key</div><div>Roles</div><div></div></div>
    <?php foreach ($conns as $c):
        $roles = [];
        foreach (Adapters::ROLES as $role) {
            $in = in_array($role, Adapters::AI_ROLES, true) ? in_array($c->id, array_column($routing->aiRole($role), 'connection'), true) : in_array($c->id, $routing->role($role), true);
            if ($in) { $roles[] = Adapters::roleLabel($role); }
        }
        $models = in_array($c->adapter, ['anthropic', 'openai', 'compatible'], true)
            ? array_filter([(string) ($c->options['planner_model'] ?? ''), (string) ($c->options['reader_model'] ?? '')]) : [];
        $check = $checkWords($c->adapter);
        // What tells it apart, said once: the provider when the name is not its own, the id when it is not the name.
        $sub = array_filter([
            strcasecmp($c->label, Adapters::label($c->adapter)) !== 0 ? Adapters::label($c->adapter) : '',
            strcasecmp($c->id, $c->label) !== 0 ? $c->id : '',
            $c->baseUrl, implode(', ', array_unique($models)),
        ]);
    ?>
      <div class="ptable conns row">
        <div class="who">
          <div class="logo-sq<?= Adapters::of($c->adapter)['recommended'] ?? false ? ' on' : '' ?>"><?= ProviderIcons::svg($c->adapter, $c->baseUrl, 18) ?></div>
          <div class="mn">
            <div><b><?= $h($c->label) ?></b></div>
            <?php if ($sub !== []): ?><small><?= $h(implode(' · ', $sub)) ?></small><?php endif ?>
          </div>
        </div>
        <div class="keycol n hint"><?= Adapters::key($c->adapter) === 'none' ? 'no key' : ($c->keyPreview() !== '' ? $h($c->keyPreview()) : 'none') ?></div>
        <div><small><?= $roles !== [] ? $h(implode(', ', $roles)) : 'no role' ?></small></div>
        <div class="end">
          <?php if ($check !== ''): ?>
          <button type="button" class="btn ghost sm" hx-post="/settings/connections/check" hx-vals='<?= $h((string) json_encode(['id' => $c->id])) ?>' hx-target="#conn-check-<?= $h($c->id) ?>" hx-swap="innerHTML" hx-disabled-elt="this" data-busy="Checking…" title="<?= $h(Adapters::check($c->adapter)['what']) ?>"><?= $h($check) ?></button>
          <?php endif ?>
          <form method="post" action="/settings/connections/remove" hx-post="/settings/connections/remove" <?= $hx ?> class="inline"
            hx-confirm="<?= $h('Remove ' . $c->label . '? It leaves every role it is in.') ?>">
            <input type="hidden" name="id" value="<?= $h($c->id) ?>">
            <button type="submit" class="btn ghost sm" data-busy="Removing…">Remove</button>
          </form>
        </div>
        <div class="conn-check" id="conn-check-<?= $h($c->id) ?>" aria-live="polite"></div>
      </div>
    <?php endforeach ?>
    <?php endif ?>
  </div>

  <form class="card panel sform" method="post" action="/settings/connections" hx-post="/settings/connections" <?= $hx ?> id="sj-conn-add">
    <div class="ph tight"><h3>Add or change a connection</h3></div>
    <?= $err('connection') ?>
    <div class="fgrid">
      <label class="field"><span>Provider</span>
        <span class="pick-row">
          <span class="pick-ic"><?php foreach (Adapters::names() as $a): ?><span data-for="<?= $h($a) ?>"<?= $adapter === $a ? '' : ' hidden' ?>><?= ProviderIcons::svg($a) ?></span><?php endforeach ?></span>
          <select name="adapter" id="sj-conn-adapter" data-fields>
            <?php foreach (Adapters::names() as $a): ?>
              <option value="<?= $h($a) ?>"<?= $adapter === $a ? ' selected' : '' ?>><?= $h(Adapters::label($a)) ?> · <?= $h(implode(', ', array_map([Adapters::class, 'roleLabel'], (array) (Adapters::of($a)['roles'] ?? [])))) ?></option>
            <?php endforeach ?>
          </select>
        </span>
      </label>
      <label class="field"><span>Name</span>
        <input name="id" value="<?= $h($v('id')) ?>" placeholder="the provider's name, like openrouter" autocomplete="off" pattern="[a-z0-9][a-z0-9-]{0,31}">
      </label>
    </div>
    <div class="fgrid" data-for="ujeebu serper serpapi scrapingbee zenrows zyte scraperapi firecrawl brightdata anthropic openai compatible">
      <label class="field"><span>API key</span>
        <input type="text" class="secret" autocomplete="off" autocapitalize="off" spellcheck="false" data-1p-ignore data-lpignore="true" data-bwignore data-form-type="other" name="key" placeholder="Paste the key (optional for an endpoint on your own machine)"<?= $inv('key') ?>>
        <?= $err('key') ?>
      </label>
      <label class="field"><span>Or the environment variable that holds it</span>
        <input name="key_env" value="<?= $h($v('key_env')) ?>" placeholder="like OPENROUTER_API_KEY" autocomplete="off"<?= $inv('key_env') ?>>
        <?= $err('key_env') ?>
      </label>
    </div>
    <label class="field" data-for="compatible ujeebu serper serpapi scrapingbee zenrows zyte scraperapi firecrawl brightdata anthropic openai"><span>Address (an OpenAI-compatible endpoint's; for the others, empty: the provider's own)</span>
      <input name="base_url" value="<?= $h($v('base_url')) ?>" placeholder="http://localhost:11434/v1" autocomplete="off" list="sj-conn-presets"<?= $inv('base_url') ?>>
      <datalist id="sj-conn-presets">
        <?php foreach ((array) (Adapters::of('compatible')['presets'] ?? []) as $name => $url): ?><option value="<?= $h($url) ?>"><?= $h($name) ?></option><?php endforeach ?>
      </datalist>
      <?= $err('base_url') ?>
    </label>
    <div class="fgrid" data-for="anthropic openai compatible">
      <label class="field"><span>Planner model</span>
        <input name="planner_model" value="<?= $h($v('planner_model')) ?>" placeholder="empty: the provider's default (the reader's on an endpoint)" autocomplete="off" list="sj-conn-models"<?= $inv('planner_model') ?>>
        <?= $err('planner_model') ?>
      </label>
      <label class="field"><span>Reader model</span>
        <input name="reader_model" value="<?= $h($v('reader_model')) ?>" placeholder="empty: the provider's default (required on an endpoint)" autocomplete="off" list="sj-conn-models"<?= $inv('reader_model') ?>>
        <?= $err('reader_model') ?>
      </label>
    </div>
    <div class="fgrid" data-for="brightdata">
      <label class="field"><span>Web Unlocker zone (pages)</span>
        <input name="zone" value="<?= $h($v('zone')) ?>" placeholder="<?= $h(\App\Lib\Harvester\Provider\BrightDataProvider::ZONE) ?>" autocomplete="off" pattern="[A-Za-z0-9_\-]{1,64}"<?= $inv('zone') ?>>
        <?= $err('zone') ?>
      </label>
      <label class="field"><span>SERP API zone (search)</span>
        <input name="serp_zone" value="<?= $h($v('serp_zone')) ?>" placeholder="<?= $h(\App\Lib\Harvester\Provider\BrightDataProvider::SERP_ZONE) ?>" autocomplete="off" pattern="[A-Za-z0-9_\-]{1,64}"<?= $inv('serp_zone') ?>>
        <?= $err('serp_zone') ?>
      </label>
    </div>
    <datalist id="sj-conn-models">
      <?php foreach (array_unique([...($modelOptions['hosted'] ?? []), ...($modelOptions['local'] ?? [])]) as $m): ?><option value="<?= $h($m) ?>"></option><?php endforeach ?>
    </datalist>
    <div class="fgrid" data-for="compatible">
      <label class="field"><span>Rates, dollars per million tokens (input, output)</span>
        <span class="money"><input name="rate_in" value="<?= $h($v('rate_in')) ?>" inputmode="decimal" placeholder="0.15" aria-label="Input rate"> <input name="rate_out" value="<?= $h($v('rate_out')) ?>" inputmode="decimal" placeholder="0.60" aria-label="Output rate"></span>
        <?= $err('rates') ?>
      </label>
      <label class="field"><span>Structured answers</span>
        <select name="json"><option value="">JSON schema (most servers)</option><option value="object"<?= $v('json') === 'object' ? ' selected' : '' ?>>JSON mode only (a server that takes no schema)</option></select>
      </label>
    </div>
    <p class="hint" data-for="compatible">An OpenAI-compatible endpoint covers a model on your own machine (Ollama, LM Studio, vLLM) and OpenRouter, Groq, Mistral, Together or Gemini's compatibility endpoint. Without rates, its calls' dollars stay unknown and each run is capped by tokens instead; 0 and 0 for a model on your own machine.</p>
    <p class="hint" data-for="builtin">The built-in fetcher needs no key: it reads pages with plain HTTP from this machine, keeps to robots.txt, asks a site at most once every <?= $h((string) (int) \App\Lib\Harvester\Provider\BuiltinFetchProvider::MIN_INTERVAL) ?> seconds and runs no JavaScript.</p>
    <p class="hint" data-for="serper">Serper searches Google: web, maps and news. Its check runs one search, which uses one of your Serper credits.</p>
    <p class="hint" data-for="serpapi">SerpApi searches Google: web, news, maps, jobs and videos. Each search is one of your plan's searches.</p>
    <p class="hint" data-for="scrapingbee">ScrapingBee reads pages and searches Google (web and news). A page is read as served first and rendered with JavaScript only when it needs it; a read the site blocks is tried once more on its premium proxies, which cost more credits.</p>
    <p class="hint" data-for="zenrows">ZenRows reads pages. A page is read as served first and rendered with JavaScript only when it needs it; a read the site blocks is tried once more on its premium proxies, rendered, which cost more credits.</p>
    <p class="hint" data-for="zyte">Zyte API reads pages. A page is read as served first and in Zyte's browser when it needs its JavaScript or the site blocks the plain read; a browser request is priced higher.</p>
    <p class="hint" data-for="scraperapi">ScraperAPI reads pages. A page is read as served first and rendered with JavaScript only when it needs it; a read the site blocks is tried once more on its premium proxies, which cost more credits.</p>
    <p class="hint" data-for="firecrawl">Firecrawl reads every page rendered and searches the web and news. A read the site blocks is tried once more on its enhanced proxies.</p>
    <p class="hint" data-for="brightdata">Bright Data reads pages through its Web Unlocker API and searches Google through its SERP API: web, news, maps and videos. Each goes to a zone of your account: empty, the default names of an account's first zones (web_unlocker1, serp_api1). A page is read as served first and rendered only when it needs its JavaScript; a read the site blocks is tried once more, rendered.</p>
    <div><button type="submit" class="btn" data-busy="Saving…">Save connection</button></div>
    <script>
    // Only the fields of the provider chosen (without JavaScript, all of them).
    (function () {
      var sel = document.getElementById('sj-conn-adapter');
      if (!sel || sel.dataset.wired) return;
      sel.dataset.wired = '1';
      function show() {
        sel.form.querySelectorAll('[data-for]').forEach(function (el) { el.hidden = el.getAttribute('data-for').split(' ').indexOf(sel.value) < 0; });
      }
      sel.addEventListener('change', show);
      show();
    })();
    </script>
  </form>

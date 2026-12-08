<?php
/**
 * Setup, step 2 of 3: the providers and the monthly AI limit, in one form. Recommended: Ujeebu (search, pages, JavaScript
 * pages, crawls) and Anthropic (the AI). Or Choose providers: search (SetupController::SEARCH: Ujeebu, Serper, SerpApi,
 * ScrapingBee, Firecrawl, Bright Data, none), pages (SetupController::PAGES: Ujeebu, ScrapingBee, ZenRows, Zyte API,
 * ScraperAPI, Firecrawl, Bright Data, the built-in fetcher) and the AI (Anthropic, OpenAI, an OpenAI-compatible endpoint with its models). Each
 * key shows in the section its provider was chosen in: one that searches and reads pages shows its one key under Search the
 * web when chosen there (Read pages then says it reads with that key), else under Read pages. Each key has its check, on click
 * only, the button saying whether it is free or uses a credit (POST /first-run/check/<provider>). "Later" goes on without
 * them. A saved key is never shown back. Each provider's icon stands before its name in the choices and the key blocks
 * (ProviderIcons). Vars ($vv): errors, mode, search, pages, ai, have, endpoint, plannerModel,
 * readerModel, free, budget, csrf.
 */
use App\Lib\Settings\{Adapters, ProviderIcons};

extract((array) ($vv ?? []));
$h = static fn($v): string => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
$err = static fn(string $k): string => isset($errors[$k]) ? '<span class="msg err field" role="alert" id="err-' . $k . '">' . $h($errors[$k]) . '</span>' : '';
$inv = static fn(string $k): string => isset($errors[$k]) ? ' aria-invalid="true" aria-describedby="err-' . $k . '"' : '';
$fetchEvery = (int) \App\Lib\Harvester\Provider\BuiltinFetchProvider::MIN_INTERVAL;
$checkLabel = static fn(string $a): string => Adapters::check($a)['cost'] === 'credits' ? 'Check (uses one credit)' : 'Check (free)';
// $f: the field's name (a provider's id; c_<id> for the same provider in Choose providers, so the two never clash).
$key = static function (string $id, string $what, string $f = '') use ($h, $err, $inv, $have, $checkLabel): string {
    $name = Adapters::label($id);
    $f = $f !== '' ? $f : $id;
    $get = (string) (Adapters::of($id)['get_key'] ?? '');
    ob_start(); ?>
    <div class="lkey-one" id="block-<?= $f ?>">
      <label for="key-<?= $f ?>"><b class="pname"><?= ProviderIcons::svg($id) ?><?= $h($name) ?></b> <span class="lkey-note"><?= $h($what) ?></span></label>
      <div class="lkey-row">
        <input type="text" class="secret" autocomplete="off" autocapitalize="off" spellcheck="false" data-1p-ignore data-lpignore="true" data-bwignore data-form-type="other" id="key-<?= $f ?>" name="<?= $f ?>"
          placeholder="<?= !empty($have[$id]) ? 'Saved. Paste a new key to replace it' : 'Paste your ' . $h($name) . ' key' ?>"<?= $inv($id) ?>>
        <button class="btn ghost" type="button" hx-post="/first-run/check/<?= $id ?>" hx-include="#key-<?= $f ?>" hx-target="#check-<?= $f ?>"
          hx-swap="innerHTML" hx-disabled-elt="this" data-busy="Checking…" title="<?= $h(Adapters::check($id)['what']) ?>"><?= $h($checkLabel($id)) ?></button>
      </div>
      <?= $err($id) ?>
      <div class="lkey-result" id="check-<?= $f ?>" aria-live="polite"></div>
      <?php if ($get !== ''): ?><p class="lkey-meta"><a href="<?= $h($get) ?>" target="_blank" rel="noopener noreferrer"><?= $h($id === 'ujeebu' ? 'Get a free Ujeebu key' : 'Get a key from ' . $name) ?></a></p><?php endif ?>
    </div>
    <?php return (string) ob_get_clean();
};
// $icon: the provider whose icon stands before the label ('' for none).
$radio = static fn(string $name, string $value, string $current, string $label, string $icon = ''): string =>
    '<label class="chk"><input type="radio" name="' . $name . '" value="' . $value . '"' . ($current === $value ? ' checked' : '') . '> '
    . ($icon !== '' ? '<span class="pname">' . ProviderIcons::svg($icon) . $h($label) . '</span>' : $h($label)) . '</label>';
?>
<section class="lauth-card wide" aria-labelledby="keys-title">
  <p class="step">Step 2 of 3</p>
  <h1 id="keys-title">Choose your providers</h1>
  <p class="lead">A search needs an AI and a way to read pages, and a search provider to find sources on the web. Each provider bills you directly; a model on your own machine and the built-in fetcher are free. Each check says before you click whether it is free.</p>
  <form method="post" action="/first-run/keys" id="keys-form">
    <input type="hidden" name="_csrf" value="<?= $h($csrf) ?>">
    <div class="lchoice" role="radiogroup" aria-label="How to set up">
      <?= $radio('mode', 'recommended', $mode, 'Recommended: Ujeebu and Anthropic') ?>
      <?= $radio('mode', 'choose', $mode, 'Choose providers') ?>
    </div>

    <fieldset class="lkey" data-mode="recommended">
      <legend>Recommended</legend>
      <?= $key('ujeebu', 'Searches the web and reads every page, JavaScript and crawls included. Ujeebu makes ScourJet.') ?>
      <?= $key('anthropic', 'The AI that plans each search and reads the pages.') ?>
    </fieldset>

    <fieldset class="lkey" data-mode="choose">
      <legend>Search the web</legend>
      <div class="lchoice"><?php foreach (\App\Controllers\SetupController::SEARCH as $a): ?><?= $a === 'none' ? $radio('search', 'none', $search, 'None')
        : $radio('search', $a, $search, $a === 'serper' ? 'Serper (web, maps and news)' : Adapters::label($a), $a) ?><?php endforeach ?></div>
      <div data-pick="search" data-value="serper"><?= $key('serper', 'Google results: web, maps and news.') ?></div>
      <div data-pick="search" data-value="serpapi"><?= $key('serpapi', 'Google results: web, news, maps, jobs and videos.') ?></div>
      <div data-slot="search"></div>
      <p class="lkey-note" data-pick="search" data-value="none"><?= $h(\App\Lib\Settings\Routing::NO_SEARCH) ?></p>
    </fieldset>

    <fieldset class="lkey" data-mode="choose">
      <legend>Read pages</legend>
      <div class="lchoice"><?php foreach (\App\Controllers\SetupController::PAGES as $a): ?><?= $radio('pages', $a, $pages, $a === 'builtin' ? 'The built-in fetcher (free)' : Adapters::label($a), $a) ?><?php endforeach ?></div>
      <div data-slot="pages">
        <div data-pick="pages search" data-value="ujeebu" data-both><?= $key('ujeebu', 'Searches and reads pages, JavaScript and crawls included.', 'c_ujeebu') ?></div>
        <div data-pick="pages search" data-value="scrapingbee" data-both><?= $key('scrapingbee', 'Reads pages, rendering JavaScript when a page needs it, and searches Google: web and news.') ?></div>
        <div data-pick="pages search" data-value="firecrawl" data-both><?= $key('firecrawl', 'Reads every page rendered, and searches the web and news.') ?></div>
        <div data-pick="pages search" data-value="brightdata" data-both><?= $key('brightdata', 'Reads pages with its Web Unlocker API and searches Google with its SERP API: web, news, maps and videos. Your zones named web_unlocker1 and serp_api1; others in Settings, Providers.') ?></div>
      </div>
      <?php foreach (['ujeebu', 'scrapingbee', 'firecrawl', 'brightdata'] as $a): ?>
      <p class="lkey-note" data-same="<?= $a ?>" hidden><?= $h('Reads pages with the ' . Adapters::label($a) . ' key above.') ?></p>
      <?php endforeach ?>
      <div data-pick="pages" data-value="zenrows"><?= $key('zenrows', 'Reads pages, rendering JavaScript when a page needs it.') ?></div>
      <div data-pick="pages" data-value="zyte"><?= $key('zyte', 'Reads pages, in a browser when a page needs its JavaScript.') ?></div>
      <div data-pick="pages" data-value="scraperapi"><?= $key('scraperapi', 'Reads pages, rendering JavaScript when a page needs it.') ?></div>
      <p class="lkey-note" data-pick="pages" data-value="builtin">Plain HTTP from this machine: it keeps to each site's robots.txt, asks a site at most once every <?= $fetchEvery ?> seconds and runs no JavaScript, so a site that blocks plain requests or draws its content with JavaScript reads empty; no site crawls.</p>
    </fieldset>

    <fieldset class="lkey" data-mode="choose">
      <legend>The AI</legend>
      <div class="lchoice"><?= $radio('ai', 'anthropic', $ai, 'Anthropic', 'anthropic') ?><?= $radio('ai', 'openai', $ai, 'OpenAI', 'openai') ?><?= $radio('ai', 'compatible', $ai, 'An OpenAI-compatible endpoint', 'compatible') ?></div>
      <div data-pick="ai" data-value="anthropic"><?= $key('anthropic', 'Claude models.', 'c_anthropic') ?></div>
      <div data-pick="ai" data-value="openai"><?= $key('openai', 'GPT models.') ?></div>
      <div class="lkey-one" data-pick="ai" data-value="compatible" id="block-compatible">
        <label for="compat-endpoint"><b class="pname"><?= ProviderIcons::svg('compatible') ?>OpenAI-compatible endpoint</b> <span class="lkey-note">A model on this machine or your network (Ollama, LM Studio, vLLM), or OpenRouter, Groq, Mistral, Together, Gemini's compatibility endpoint.</span></label>
        <input id="compat-endpoint" name="endpoint" value="<?= $h($endpoint) ?>" placeholder="http://localhost:11434/v1" list="compat-presets" autocomplete="off" spellcheck="false"<?= $inv('endpoint') ?>>
        <datalist id="compat-presets"><?php foreach ((array) (Adapters::of('compatible')['presets'] ?? []) as $n => $u): ?><option value="<?= $h($u) ?>"><?= $h($n) ?></option><?php endforeach ?></datalist>
        <div class="lkey-row">
          <input id="compat-reader" name="reader_model" value="<?= $h($readerModel) ?>" placeholder="reader model, like qwen3.5:9b" aria-label="Reader model" autocomplete="off"<?= $inv('reader_model') ?>>
          <input id="compat-planner" name="planner_model" value="<?= $h($plannerModel) ?>" placeholder="planner model (empty: the reader's)" aria-label="Planner model" autocomplete="off">
        </div>
        <div class="lkey-row">
          <input type="text" class="secret" autocomplete="off" autocapitalize="off" spellcheck="false" data-1p-ignore data-lpignore="true" data-bwignore data-form-type="other" id="compat-key" name="compatible_key" placeholder="its key, if it needs one" aria-label="Endpoint key">
          <button class="btn ghost" type="button" hx-post="/first-run/check/compatible" hx-include="#compat-endpoint,#compat-reader,#compat-planner,#compat-key" hx-target="#check-compatible"
            hx-swap="innerHTML" hx-disabled-elt="this" data-busy="Checking…">Check (free)</button>
        </div>
        <?= $err('endpoint') ?><?= $err('reader_model') ?>
        <div class="lkey-result" id="check-compatible" aria-live="polite"></div>
        <label class="chk"><input type="checkbox" name="free" value="1"<?= $free ? ' checked' : '' ?>> It runs on my own hardware: its calls cost nothing</label>
        <p class="lkey-meta"><span>Otherwise its dollars stay unknown until you set its rates in Settings, and each run is capped by tokens. The planner's model must plan well enough to meet ScourJet's plan checks; a small local model may not.</span></p>
      </div>
    </fieldset>

    <div data-ai-limit>
      <label class="field"><span>Monthly AI limit</span>
        <span class="lbudget">$ <input type="number" name="ai_limit" min="0" step="0.01" inputmode="decimal" value="<?= $h($budget) ?>" required<?= $inv('ai_limit') ?>></span>
        <?= $err('ai_limit') ?>
      </label>
      <p class="lkey-note">The monthly AI limit is ScourJet's own check before each AI step, not a cap at your AI provider: set one there too.</p>
    </div>
    <p class="lkey-note">Your searches' text, queries, page addresses and page text go to these providers (with a model of your own and the built-in fetcher, only to the sites read). Settings, Providers and Routing hold more connections and their order.</p>
    <div class="actions">
      <button class="btn" type="submit" data-busy="Saving…">Save and continue</button>
      <a href="/first-run/finish">Later</a>
    </div>
  </form>
  <script>
  // Only the chosen path and the chosen providers' fields are shown (without JavaScript, all of them are).
  (function () {
    var form = document.getElementById('keys-form');
    if (!form) return;
    function val(n) { var r = form.querySelector('input[name="' + n + '"]:checked'); return r ? r.value : ''; }
    function show() {
      var mode = val('mode');
      form.querySelectorAll('[data-mode]').forEach(function (el) { el.hidden = el.getAttribute('data-mode') !== mode; el.disabled = el.hidden; });
      // A provider that both searches and reads pages has one key, shown where it was chosen: under Search the web when it
      // searches (Read pages then says it uses that key), else under Read pages.
      var slots = { search: form.querySelector('[data-slot="search"]'), pages: form.querySelector('[data-slot="pages"]') };
      form.querySelectorAll('[data-both]').forEach(function (el) {
        var home = val('search') === el.getAttribute('data-value') ? slots.search : slots.pages;
        if (home && el.parentNode !== home) home.appendChild(el);
      });
      form.querySelectorAll('[data-same]').forEach(function (el) {
        var want = el.getAttribute('data-same');
        el.hidden = !(val('search') === want && val('pages') === want);
      });
      form.querySelectorAll('[data-pick]').forEach(function (el) {
        var want = el.getAttribute('data-value');
        el.hidden = !el.getAttribute('data-pick').split(' ').some(function (n) { return val(n) === want; });
      });
      // A model on your own hardware costs nothing: no monthly AI limit to set (the saved one is kept for a paid AI later).
      var free = form.querySelector('input[name="free"]');
      var noCost = mode === 'choose' && val('ai') === 'compatible' && free && free.checked;
      form.querySelectorAll('[data-ai-limit]').forEach(function (el) {
        el.hidden = noCost;
        el.querySelectorAll('input').forEach(function (i) { i.disabled = noCost; });
      });
    }
    // An endpoint on this machine or the local network (empty: the localhost placeholder) is a model of your own: tick
    // "It runs on my own hardware" for the person, and untick it again for a public address, but only if the page ticked it.
    var endpoint = form.querySelector('#compat-endpoint'), freeBox = form.querySelector('input[name="free"]');
    function isLocal(u) {
      var host = (u || '').trim().replace(/^[a-z]+:\/\//i, '').split(/[\/:?#]/)[0].toLowerCase();
      if (host === '' || host === 'localhost' || host === '[' || host.indexOf('.') === -1 && !/^\[/.test(host)) return true;
      if (/^127\.|^10\.|^192\.168\.|^172\.(1[6-9]|2\d|3[01])\.|^169\.254\./.test(host)) return true;
      if (/\.(local|lan|home|internal)$/.test(host) || /^\[(::1|f[cd])/i.test(u.replace(/^[a-z]+:\/\//i, ''))) return true;
      return false;
    }
    function guessFree() {
      if (!endpoint || !freeBox || val('ai') !== 'compatible' || freeBox.dataset.user === '1') return;
      var local = isLocal(endpoint.value);
      if (local && !freeBox.checked) { freeBox.checked = true; freeBox.dataset.auto = '1'; }
      else if (!local && freeBox.checked && freeBox.dataset.auto === '1') { freeBox.checked = false; delete freeBox.dataset.auto; }
    }
    if (freeBox) freeBox.addEventListener('change', function () { delete freeBox.dataset.auto; freeBox.dataset.user = '1'; });
    if (endpoint) endpoint.addEventListener('input', function () { guessFree(); show(); });
    form.querySelectorAll('input[type=radio]').forEach(function (r) { r.addEventListener('change', function () { guessFree(); show(); }); });
    if (freeBox) freeBox.addEventListener('change', show);
    guessFree();
    show();
  })();
  </script>
</section>

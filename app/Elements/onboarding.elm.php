<?php
/**
 * First-run onboarding, shown by the layout only when no data-provider key is configured.
 * A welcome modal on first load; dismissing it (without adding a key) leaves a slim banner
 * under the top bar until a key exists. Both point to a free Ujeebu key. Dismissal is
 * client-side (localStorage); whether a key exists is decided server-side (the layout only
 * includes this when it doesn't). Styles: .onboard* in sj.css.
 *
 * Params: $signupUrl, $pricingUrl
 */
$signupUrl  = $signupUrl  ?? 'https://ujeebu.com/signup';
$pricingUrl = $pricingUrl ?? 'https://ujeebu.com/pricing';
$he = fn($v): string => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
?>
<div id="sj-onboard-banner" class="onboard-bar" hidden>
  <span>Add a way to read pages to start collecting (a Ujeebu key, another page provider's key, or the built-in fetcher), or get a free Ujeebu key.</span>
  <a href="<?= $he($signupUrl) ?>" target="_blank" rel="noopener">Get a free Ujeebu key</a>
  <button type="button" class="btn ghost sm" id="sj-onboard-reopen">Connect</button>
</div>

<div id="sj-onboard-modal" class="modal-wrap" hidden>
  <div class="modal card onboard" role="dialog" aria-modal="true" aria-labelledby="sj-onboard-title">
    <h3 id="sj-onboard-title">Welcome to ScourJet</h3>
    <p>ScourJet runs on providers of yours: an AI that plans each search and reads the pages into rows (<b>Anthropic</b>, <b>OpenAI</b>, or an OpenAI-compatible endpoint such as a model on your own machine), and a provider that searches the web and reads the pages: a <b>Ujeebu</b> key covers both, and a free one takes a minute. Your keys, your budget: costs are metered at provider rates with no markup.</p>
    <div class="onboard-note">
      <b>A run needs a mix of endpoints</b>
      <span><b>Search</b> to find sources, <b>Scrape</b> to fetch pages and read them into rows (site recipes and page markdown). One Ujeebu key covers both, or use the search and page APIs you already have (Serper, SerpApi, ScrapingBee, ZenRows, Zyte API, ScraperAPI, Firecrawl, Bright Data) or the built-in fetcher for the pages.</span>
    </div>
    <a class="btn onboard-cta" href="<?= $he($signupUrl) ?>" target="_blank" rel="noopener"><?= \App\Lib\Settings\ProviderIcons::svg('ujeebu') ?>Get a free Ujeebu key</a>
    <p class="onboard-or"><span>Already have one?</span></p>
    <form class="onboard-key" method="post" action="/settings/providers">
      <label class="sr-only" for="sj-onboard-key">Ujeebu API key</label>
      <input type="text" class="secret" autocomplete="off" autocapitalize="off" spellcheck="false" data-1p-ignore data-lpignore="true" data-bwignore data-form-type="other" id="sj-onboard-key" name="ujeebu" placeholder="Paste your Ujeebu API key">
      <button type="submit" class="btn" data-busy="Saving…">Save and start</button>
    </form>
    <div class="actions">
      <a class="btnlink" href="/settings?tab=providers" id="sj-onboard-other">Use another provider</a>
      <span class="grow"></span>
      <button type="button" class="textbtn" id="sj-onboard-dismiss">Maybe later</button>
    </div>
  </div>
</div>

<script>
(function () {
  var KEY = 'sj-onboard-dismissed';
  var modal  = document.getElementById('sj-onboard-modal');
  var banner = document.getElementById('sj-onboard-banner');
  if (!modal || !banner) return;
  var dismissed = false, opener = null;
  try { dismissed = localStorage.getItem(KEY) === '1'; } catch (e) {}

  function showModal(from) { opener = from || null; modal.hidden = false; banner.hidden = true; }
  function showBanner() { modal.hidden = true; banner.hidden = false; if (opener) { opener = null; document.getElementById('sj-onboard-reopen').focus(); } }
  function dismiss()    { try { localStorage.setItem(KEY, '1'); } catch (e) {} showBanner(); }

  if (dismissed) { showBanner(); } else { showModal(); }

  document.getElementById('sj-onboard-dismiss').addEventListener('click', dismiss);
  document.getElementById('sj-onboard-reopen').addEventListener('click', function (e) { showModal(e.currentTarget); });
  // "Use another provider" navigates to Settings: mark dismissed first so the modal
  // doesn't cover the destination (it shows on every keyless page).
  var other = document.getElementById('sj-onboard-other');
  if (other) other.addEventListener('click', function () { try { localStorage.setItem(KEY, '1'); } catch (e) {} });
  // A click on the backdrop (not the card) or Esc dismisses to the banner.
  modal.addEventListener('click', function (e) { if (e.target === modal) dismiss(); });
  document.addEventListener('keydown', function (e) { if (e.key === 'Escape' && !modal.hidden) dismiss(); });
})();
</script>

<?php
/**
 * Setup's first screen: what ScourJet needs, then the setup code. The installer's link (/setup#t=...) fills the field and
 * sends it (setup.js); without JavaScript the person pastes the code or the whole link. Vars ($vv): msg, csrf.
 */
extract((array) ($vv ?? []));
$h = static fn($v): string => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
?>
<section class="lauth-card" aria-labelledby="setup-title">
  <h1 id="setup-title">Set up ScourJet</h1>
  <p class="lead">ScourJet needs three things, each from the provider you choose:</p>
  <ul class="needs">
    <li><b>An AI:</b> Anthropic, OpenAI, or an OpenAI-compatible endpoint (a model on your own machine, OpenRouter, Groq and others).</li>
    <li><b>A web search:</b> Ujeebu (one key for search and pages; Ujeebu makes ScourJet), Serper, SerpApi, ScrapingBee, Firecrawl or Bright Data.</li>
    <li><b>A page reader:</b> Ujeebu, ScrapingBee, ZenRows, Zyte API, ScraperAPI, Firecrawl, Bright Data, or the built-in fetcher.</li>
  </ul>
  <p class="hint">Each provider bills you directly; a model on your own machine and the built-in fetcher are free. You choose them after the password.</p>
  <?php if (($msg ?? '') !== ''): ?><p class="msg err" role="alert"><?= $h($msg) ?></p><?php endif ?>
  <form method="post" action="/setup/token" id="setup-token-form">
    <input type="hidden" name="_csrf" value="<?= $h($csrf) ?>">
    <label class="field"><span>Setup code</span>
      <input type="text" class="secret" autocomplete="off" autocapitalize="off" spellcheck="false" data-1p-ignore data-lpignore="true" data-bwignore data-form-type="other" name="token" required aria-describedby="setup-token-hint">
    </label>
    <p class="hint" id="setup-token-hint">The link the installer printed fills this in. For a new code, run <code>scourjet setup:token</code> on this machine.</p>
    <button class="btn wide" type="submit" data-busy="Checking…">Continue</button>
  </form>
</section>

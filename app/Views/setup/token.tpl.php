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
  <p class="lead">ScourJet needs an AI (Anthropic, OpenAI, or an OpenAI-compatible endpoint: a model on your own machine, OpenRouter, Groq...) and a way to read the web: one Ujeebu key for search and pages (Ujeebu makes ScourJet), or the page and search APIs you already use (ScrapingBee, ZenRows, Zyte API, ScraperAPI, Firecrawl, Serper, SerpApi), or the built-in fetcher for pages. Each provider bills you directly; a model on your own machine and the built-in fetcher are free.</p>
  <?php if (($msg ?? '') !== ''): ?><p class="msg err" role="alert"><?= $h($msg) ?></p><?php endif ?>
  <form method="post" action="/setup/token" id="setup-token-form">
    <input type="hidden" name="_csrf" value="<?= $h($csrf) ?>">
    <label class="field"><span>Setup code</span>
      <input type="password" name="token" autocomplete="off" spellcheck="false" required aria-describedby="setup-token-hint">
    </label>
    <p class="hint" id="setup-token-hint">The link the installer printed fills this in. For a new code, run <code>scourjet setup:token</code> on this machine.</p>
    <button class="btn wide" type="submit" data-busy="Checking…">Continue</button>
  </form>
</section>

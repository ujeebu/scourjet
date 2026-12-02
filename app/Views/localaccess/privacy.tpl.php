<?php
/**
 * Self-hosted: everything that leaves this machine, and when. Facts only, no checkbox (the 1.0 legal drafts' list of what
 * the product does, self-hosted version). Where each is true in the code: the AI and the providers are the install's
 * (Settings\ProviderSetup); the built-in fetcher keeps to robots.txt (Provider\BuiltinFetchProvider); the content check
 * asks Anthropic, only with an Anthropic key (Harvester\Policy\PolicyCheck); the data APIs are called from this server (Engine\DataApi); the site guides are fetched
 * daily only once a Ujeebu key is set, the key never sent with them, and a failed copy never replaces a good one
 * (bin/scourjet-scheduler.php, Harvester\Knowledge\KnowledgeSync::allowed);
 * the model lists daily (ModelCatalog::refreshAll); AI recordings 90 days (harvester.yml llm.retention_days); the planning
 * log off self-hosted (Engine\Log\LogSwitch); page reveals off unless the parked switch is on (so not named here); what installing
 * downloads (deploy/selfhost/install.sh: the release's source archive checked against its SHA-256, the Dockerfile's base images
 * by digest, Debian's packages and composer.lock's, or a published image by digest).
 * Change this page when any of them changes. Vars ($vv): signedIn.
 */
extract((array) ($vv ?? []));
?>
<section class="lauth-card wide lprivacy" aria-labelledby="privacy-title">
  <h1 id="privacy-title">What leaves this machine</h1>
  <p class="lead">ScourJet runs here and keeps its data here. This is everything it sends elsewhere, and when.</p>

  <h2>When a search plans or runs</h2>
  <ul>
    <li><b>Your AI provider</b>, with your key: the request, your notes and messages, the text of the pages a search reads and the rows it checks. Anthropic and OpenAI are in the United States. With an OpenAI-compatible endpoint, all of it goes to that endpoint: on this machine or your network (Ollama, LM Studio, vLLM) to no AI company, or to the gateway you named (OpenRouter, Groq...). An AI role that starts on a model of your own network never moves on to a cloud one. With an Anthropic key, the content check before a search starts sends the request to Anthropic too.</li>
    <li><b>Your search provider</b> (Ujeebu, Serper, SerpApi, ScrapingBee, Firecrawl or Bright Data), with your key: the search queries.</li>
    <li><b>Your page provider</b> (Ujeebu, ScrapingBee, ZenRows, Zyte API, ScraperAPI, Firecrawl or Bright Data), with your key: the addresses of the pages to fetch. It fetches the pages and sends them back. Ujeebu makes ScourJet.</li>
    <li><b>The sites a search reads</b>, when the built-in fetcher is on: it asks them for their pages from this machine, so they see its address and ScourJet's user agent.</li>
    <li><b>Data sources</b>, the ones on in <a href="/settings?tab=sources">Settings, Data sources</a> (OpenAlex, arXiv, TED and the others): a search that uses one sends its filters straight to it, with its key when it takes one.</li>
  </ul>

  <h2>On its own</h2>
  <ul>
    <li><b>Ujeebu's public site guides</b>, once a day once you have added a Ujeebu key (the key is not sent with them): what the planner knows about sites. Without a key, ScourJet keeps the guides it ships with and fetches none. A copy that fails its checks never replaces the one you have.</li>
    <li><b>The model lists</b> in Settings, once a day: asked from your AI provider with your key. No request text goes with it.</li>
    <li><b>Your Ujeebu balance</b>, when you open Credits or click Check.</li>
    <li><b>Notifications you set up</b>: email through the mail server you enter, and the webhook address you enter.</li>
  </ul>

  <h2>When you install or upgrade</h2>
  <ul>
    <li><b>The installer</b> downloads the release's source archive from GitHub and checks it against the checksum it carries, then builds the ScourJet image on this machine. The build downloads its two base images (PHP and Composer, each pinned by its digest), Debian's packages and the PHP packages named in the release's lock file. A release that publishes its image is pulled instead, by its digest.</li>
  </ul>

  <h2>Never</h2>
  <ul>
    <li>No telemetry, no usage statistics and no update check.</li>
  </ul>

  <h2>Kept on this machine</h2>
  <ul>
    <li>Your searches, rows, runs, plans and costs, and your keys (only this install's account can read the file).</li>
    <li>Recordings of the AI's calls, with their full prompts (page text and the request), for 90 days.</li>
    <li>The planning log is off.</li>
  </ul>

  <h2>Robots</h2>
  <ul>
    <li>Pages fetched by your page provider (Ujeebu) follow that provider's robots handling. A page robots.txt keeps the built-in fetcher out of is never sent to another provider instead.</li>
    <li>The built-in fetcher reads each site's robots.txt first and keeps to it, asks a site at most once every <?= (int) \App\Lib\Harvester\Provider\BuiltinFetchProvider::MIN_INTERVAL ?> seconds, and never reads a private network address.</li>
  </ul>
  <?php if (!empty($signedIn)): ?><p><a href="/settings?tab=data">Where your data lives</a></p><?php endif ?>
</section>

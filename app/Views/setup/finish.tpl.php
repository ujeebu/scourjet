<?php
/**
 * Setup, step 3 of 3: two ways on. The demo search (when it is there), and a first search from three requests that work
 * today, with what planning spends said before it starts. Without the keys, the requests are shown off, with the link
 * that adds them; with no search provider, what a search then reads. Vars ($vv): demo (its id or ''), notice (LocalKeys::notice
 * or null), searchNote (LocalKeys::searchNote or null), examples.
 */
extract((array) ($vv ?? []));
$h = static fn($v): string => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
?>
<section class="lauth-card wide" aria-labelledby="done-title">
  <p class="step">Step 3 of 3</p>
  <h1 id="done-title">ScourJet is ready</h1>
  <?php if ($demo !== ''): ?>
  <div class="lnext">
    <h2>Open the demo</h2>
    <p class="hint">A finished search of 40 research papers, recorded from OpenAlex. It used no key and spent nothing.</p>
    <p><a class="btn" href="/datasets/<?= $h(rawurlencode($demo)) ?>">Open the demo</a></p>
  </div>
  <?php endif ?>
  <div class="lnext"<?= $notice !== null ? ' aria-disabled="true"' : '' ?>>
    <h2>Run your first search</h2>
    <?php if ($notice !== null): ?>
      <p class="msg warn" role="status"><span><?= $h($notice['text']) ?></span> <a href="<?= $h($notice['href']) ?>"><?= $h($notice['link']) ?></a></p>
    <?php elseif (($searchNote ?? null) !== null): /* the AI and a way to read pages, but no search provider */ ?>
      <p class="msg warn" role="status"><span><?= $h($searchNote) ?></span> <a href="/first-run/keys">Add a search provider</a></p>
    <?php endif ?>
    <ul>
      <?php foreach ($examples as $e): ?>
        <li><a href="/?prompt=<?= $h(rawurlencode($e['prompt'])) ?>"<?= $notice !== null ? ' tabindex="-1" aria-disabled="true"' : '' ?>><?= $h($e['title']) ?><span><?= $h($e['sub']) ?></span></a></li>
      <?php endforeach ?>
    </ul>
    <p class="hint">Planning spends a little AI before the plan card; passes spend nothing until Proceed.</p>
  </div>
  <p class="hint"><a href="/privacy">What leaves this machine</a></p>
</section>

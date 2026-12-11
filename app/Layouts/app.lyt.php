<?php
/**
 * App shell: top bar (the brand home, how many searches run now, New search, the balance, the bell, the account menu holding
 * the app's places: Searches, Usage, Billing, API keys (hosted, once the API is open), Settings; hosted, Help too once a support
 * address is set) over the page grid, then the shared confirm
 * dialog, toast and polite live region. On a phone New search is its mark and the balance is in the
 * account menu. Styling lives in /css/sj.css; behaviour
 * (menus, Esc, Ctrl/Cmd+K, sjAnnounce, sjConfirm, sjToast, the combobox)
 * in /js/sj.js.
 */
// The framework hands the layout the controller's public props under `viewVars`
// (set as $this->viewVars on the View object), not as bare locals.
$vv = (isset($this->viewVars) && is_array($this->viewVars)) ? $this->viewVars
    : ((isset($viewVars) && is_array($viewVars)) ? $viewVars : []);
$edition      = $vv['edition'] ?? ($edition ?? 'community');
$isCommunity  = $vv['isCommunity'] ?? ($isCommunity ?? ($edition !== 'cloud'));
$editionLabel = ($edition === 'cloud') ? 'Cloud' : 'Community';
$h = fn(string $v): string => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
// Hosted edition (set by AppController::page() via HostedView::shell()): the account, its balance,
// the CSRF token. Null self-hosted, which keeps the neutral look and the paste-your-key setup.
$hosted = $vv['hosted'] ?? ($hosted ?? null);
// Self-hosted behind its gate (LocalGate): the admin's CSRF token, Sign out and the privacy page; setup asks for the keys,
// so the paste-your-key onboarding is not shown.
$local = $hosted === null && \App\Lib\Local\LocalSession::signedIn();
$localCsrf = $local ? \App\Lib\Local\LocalSession::csrf() : '';
// A page with the Details panel beside its main area (the workbook): see the skip links and the main below.
$panelBeside = !empty($vv['panelBeside'] ?? ($panelBeside ?? false));

// Credit balance (set by AppController::page() via CreditsService::peek()).
$credits          = $vv['credits'] ?? ($credits ?? ['hasKey' => false, 'remaining' => null, 'used' => null, 'quota' => null, 'stale' => false]);
$hasProviderKey   = $vv['hasProviderKey'] ?? ($hasProviderKey ?? ($credits['hasKey'] ?? false));
$creditsRemaining = $credits['remaining'];
$creditsLabel     = $hosted !== null ? ($creditsRemaining !== null ? number_format($creditsRemaining) . ' credits' : 'Credits')
    : (!$hasProviderKey ? 'Add key'
    : ($creditsRemaining !== null ? number_format($creditsRemaining) . ' credits' : 'Credits'));
$creditsHref = $hosted !== null ? '/account' : '/credits';

// In-app notification feed (set by AppController::page() via NotificationStore): the badge counts
// the ones not seen yet, Mark all as read shows while any is not read.
$notif       = $vv['notifications'] ?? ($notifications ?? ['unseen' => 0, 'unread' => 0, 'items' => []]);
$notifUnseen = (int) ($notif['unseen'] ?? 0);
$notifUnread = (int) ($notif['unread'] ?? 0);
$notifItems  = (array) ($notif['items'] ?? []);

// The searches planning or running now (AppController::page()); sj.js keeps it current from the bell's poll.
$runningNow  = (int) ($vv['runningNow'] ?? ($runningNow ?? 0));
// Its name starts with what it shows ("2 running"), so speech input and screen readers match the words on screen (WCAG 2.5.3).
$runningName = static fn(int $n): string => $n . ' running, show ' . ($n === 1 ? 'the search' : 'the searches');

// Active nav item, from the real request path.
$path = parse_url((string) ($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH) ?: '/';
$section = '';
if ($path === '/')                                                   { $section = 'new'; }
elseif (str_starts_with($path, '/searches')
     || str_starts_with($path, '/projects')
     || str_starts_with($path, '/datasets'))                         { $section = 'searches'; }
elseif (str_starts_with($path, '/usage')
     || str_starts_with($path, '/costs'))                            { $section = 'usage'; }
elseif (str_starts_with($path, '/settings'))                         { $section = 'settings'; }
elseif (str_starts_with($path, '/account/keys'))                     { $section = 'keys'; }
elseif (str_starts_with($path, '/account')
     || str_starts_with($path, '/billing')
     || str_starts_with($path, '/credits'))                          { $section = 'billing'; }
// The app's places live in the account menu (the top bar holds the brand, New search, the balance,
// the bell and the account), as Ujeebu's own app does: a top bar's links are for signed-out visitors.
$nav = [
    ['key' => 'searches', 'label' => 'Searches', 'href' => '/searches'],
    ['key' => 'usage',    'label' => 'Usage',    'href' => '/usage'],
    ['key' => 'billing',  'label' => 'Billing',  'href' => $hosted !== null ? '/account' : '/billing'],
    // Hosted, once the API is open (Switches::apiOpen; off until launch): the API keys page.
    ...($hosted !== null && \App\Lib\Edition\Extensions::api()->isOpen() ? [['key' => 'keys', 'label' => 'API keys', 'href' => '/account/keys']] : []),
    ['key' => 'settings', 'label' => 'Settings', 'href' => '/settings'],
];
?><!DOCTYPE html>
<html lang="en"<?= $hosted !== null ? ' data-edition="hosted"' : '' ?>>
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title><?= $h((string) ($this->viewTitle ?? '') ?: 'ScourJet') ?></title>
  <link rel="icon" type="image/svg+xml" href="/favicon.svg">
  <link rel="apple-touch-icon" href="/apple-touch-icon.png">
  <link rel="preload" href="/fonts/manrope-latin.woff2" as="font" type="font/woff2" crossorigin>
  <link rel="stylesheet" href="/css/sj.css?v=<?= @filemtime(dirname(__DIR__) . '/Static/css/sj.css') ?: '1' ?>">
  <?php if ($local): ?><meta name="csrf-token" content="<?= $h($localCsrf) ?>"><?php endif ?>
  <?php if ($hosted !== null): ?>
  <meta name="csrf-token" content="<?= $h($hosted['csrf']) ?>">
  <?php $look = \App\Lib\Edition\Extensions::pages()->look(); /* the edition's look over the core's */ ?>
  <?php foreach ($look['fonts'] as $font): ?><link rel="preload" href="<?= $h($font) ?>" as="font" type="font/woff2" crossorigin><?php endforeach ?>
  <?php foreach ($look['stylesheets'] as $css): ?><link rel="stylesheet" href="<?= $h($css) ?>"><?php endforeach ?>
  <?php endif ?>
  <?= $this->viewStyleSheets ?? '' ?>
  <script src="/js/htmx.min.js" defer></script>
  <script src="/js/palette.js?v=<?= @filemtime(dirname(__DIR__) . '/Static/js/palette.js') ?: '1' ?>" defer></script>
  <script src="/js/sj.js?v=<?= @filemtime(dirname(__DIR__) . '/Static/js/sj.js') ?: '1' ?>" defer></script>
</head>
<body data-now="<?= gmdate('Y-m-d\TH:i:s\Z', \App\Lib\Clock::now()) /* the server's time: a step's time going counts on it (sj.js) */ ?>">
<a class="skip" href="#main-content">Skip to content</a>
<?php /* A page with the command center beside its main area (the workbook, spec 6.4): the view renders its own main,
         the command center an aside beside it, not inside it; a second skip link reaches its prompt (cc.js). */ ?>
<?php if ($panelBeside): ?><a class="skip" href="#cc">Skip to the command center</a><?php endif ?>
<header class="top">
  <?= $this->element('brand', ['lockup' => $hosted !== null ? 'img' : 'text', 'beta' => $hosted !== null], null, true) ?>
  <span class="grow"></span>
  <span class="tr">
  <?php /* New search is an action, not a place: a quiet button on the right, the same on every page (Home
           included), never the orange primary, which stays the page's own. */ ?>
  <?php /* While searches plan or run: a pulsing dot and "2 running" (the count alone on a phone), to the
           Searches list filtered to them; hidden when none does. Never orange: the run colour. */ ?>
  <a class="running" href="/searches?status=running" data-running title="Searches running now" aria-label="<?= $h($runningName($runningNow)) ?>"<?= $runningNow > 0 ? '' : ' hidden' ?>><span class="pulse" aria-hidden="true"></span><span class="rn n"><?= $runningNow ?></span><span class="lbl"> running</span></a>
  <a class="btn ghost sm newsearch" href="/"<?= $section === 'new' ? ' aria-current="page"' : '' ?>><svg viewBox="0 0 16 16" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" aria-hidden="true"><path d="M8 3.5v9M3.5 8h9"/></svg><span class="lbl">New search</span></a>
  <a class="credits hide-sm n" href="<?= $creditsHref ?>" title="<?= $hosted !== null ? 'Billing and usage' : 'Credits' ?>"><?= $h($creditsLabel) ?></a>

  <span class="mw bell" data-notif-feed="/notifications" data-unseen="<?= $notifUnseen ?>" data-unread="<?= $notifUnread ?>">
    <button class="circ sm" type="button" id="bellBtn" data-menu data-menu-target="#bellMenu" aria-haspopup="true" aria-expanded="false" title="Notifications" aria-label="Notifications<?= $notifUnseen > 0 ? ', ' . $notifUnseen . ' new' : '' ?>">
      <svg viewBox="0 0 20 20" fill="none" stroke="currentColor" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M10 3a4 4 0 0 0-4 4c0 4-1.5 5-1.5 5h11S14 11 14 7a4 4 0 0 0-4-4Z"/><path d="M8.5 15.5a1.5 1.5 0 0 0 3 0"/></svg>
      <?php if ($notifUnseen > 0): ?><span class="badge n" data-menu-badge><?= $notifUnseen > 99 ? '99+' : $notifUnseen ?></span><?php endif ?>
    </button>
    <div class="menu wide" id="bellMenu" hidden>
      <div class="head nhead"><span>Notifications</span><button type="button" class="textbtn nall" data-notif-all<?= $notifUnread > 0 ? '' : ' hidden' ?>>Mark all as read</button></div>
      <div id="bellList">
      <?php
        // The ones not seen yet first under "New", the rest under "Earlier" (both headings only when
        // both exist), newest first in each. Opening the panel makes them seen (the badge clears);
        // an unread one keeps its dot and bolder title until it is opened or Mark all as read is
        // pressed (sj.js). When each happened, in words, its exact time in the title.
        $newItems = array_values(array_filter($notifItems, static fn($n) => empty($n['seen']) && empty($n['read'])));
        $seenItems = array_values(array_filter($notifItems, static fn($n) => !empty($n['seen']) || !empty($n['read'])));
        $nitem = static function (array $ni) use ($h): string {
            $unread = empty($ni['read']);
            $ts = (string) ($ni['ts'] ?? '');
            $words = \App\Lib\Notify\RelativeTime::words($ts);
            $body = (string) ($ni['body'] ?? '');
            // Its accessible name: unread or not, the title, the line and when (sj.js keeps "when" current).
            $said = array_filter([($unread ? 'Unread: ' : '') . ($ni['title'] ?? 'Update') . '.',
                trim($body) === '' ? '' : (preg_match('/[.!?]$/', trim($body)) === 1 ? trim($body) : trim($body) . '.'), $words === '' ? '' : $words . '.'],
                static fn(string $p): bool => $p !== '');
            return '<a class="nitem' . ($unread ? ' unread' : '') . (!empty($ni['resolved']) ? ' handled' : '') . '" href="' . $h(($ni['url'] ?? '') !== '' ? $ni['url'] : '/searches') . '" data-id="' . $h($ni['id'] ?? '') . '"'
                . (empty($ni['seen']) && $unread ? ' data-new' : '')
                . ' aria-label="' . $h(implode(' ', $said)) . '">'
                . ($unread ? '<i class="ndot" aria-hidden="true"></i>' : '')
                . '<span class="st ' . $h($ni['pillClass'] ?? 'done') . '">' . $h($ni['pill'] ?? 'Done') . '</span>'
                . '<b>' . $h($ni['title'] ?? 'Update') . '</b><span>' . $h($body) . '</span>'
                . ($words !== '' ? '<time class="nwhen" datetime="' . $h(\App\Lib\Notify\RelativeTime::attr($ts)) . '" title="' . $h(\App\Lib\Notify\RelativeTime::exact($ts) . ' UTC') . '">' . $h($words) . '</time>' : '')
                . '</a>';
        };
      ?>
      <?php if ($notifItems === []): ?>
        <div class="empty">No notifications yet. Finished searches and searches that need you show up here.</div>
      <?php else: ?>
        <?php if ($newItems !== [] && $seenItems !== []): ?><div class="nsec">New</div><?php endif ?>
        <?php foreach ($newItems as $ni) { echo $nitem($ni); } ?>
        <?php if ($newItems !== [] && $seenItems !== []): ?><div class="nsec">Earlier</div><?php endif ?>
        <?php foreach ($seenItems as $ni) { echo $nitem($ni); } ?>
      <?php endif ?>
      </div>
    </div>
  </span>

  <span class="mw acct">
    <?php // The account as a circle with its initial (hosted), else a person glyph; its menu holds the email, the balance, Billing and usage, Sign out.
      $initial = $hosted !== null ? strtoupper(substr((string) preg_replace('/[^A-Za-z0-9]/', '', (string) $hosted['email']), 0, 1)) : ''; ?>
    <button class="circ sm avatar" type="button" data-menu data-menu-target="#accountMenu" aria-haspopup="true" aria-expanded="false" aria-label="Account and pages" title="Searches, Usage, Billing, Settings"><?php if ($initial !== ''): ?><span aria-hidden="true"><?= $h($initial) ?></span><?php else: ?><svg viewBox="0 0 16 16" fill="none" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" aria-hidden="true"><circle cx="8" cy="5.6" r="2.6"/><path d="M3 13.5c.8-2.5 2.7-3.7 5-3.7s4.2 1.2 5 3.7"/></svg><?php endif ?></button>
    <div class="menu acct-menu" id="accountMenu" hidden>
      <?php if ($hosted !== null): ?>
      <div class="acct-id">
        <b><?= $h($hosted['email']) ?></b>
        <span class="acct-bal n"><?= $hosted['credits'] !== null ? $h(number_format($hosted['credits'])) . ' credits' : 'Balance unavailable' ?></span>
      </div>
      <hr>
      <?php endif ?>
      <nav class="acct-nav" aria-label="Main">
        <?php foreach ($nav as $nv): ?>
          <a href="<?= $h($nv['href']) ?>"<?= $nv['key'] === $section ? ' aria-current="page"' : '' ?>><?= $h($nv['label']) ?></a>
        <?php endforeach ?>
      </nav>
      <hr>
      <?php if ($hosted !== null): ?>
      <a href="<?= $h($hosted['dashboardUrl']) ?>" target="_blank" rel="noopener">Invoices and plans</a>
      <a href="/why-scourjet">Why ScourJet</a>
      <a href="/examples">Examples</a>
      <?php if (!empty($hosted['help'])): ?><a href="/help"<?= $path === '/help' ? ' aria-current="page"' : '' ?>>Help</a><?php endif ?>
      <?php if (!empty($hosted['admin'])): ?><a href="/admin/analytics"<?= str_starts_with($path, '/admin/') ? ' aria-current="page"' : '' ?>>Admin</a><?php endif ?>
      <hr>
      <form method="post" action="/signout" class="menu-form">
        <input type="hidden" name="_csrf" value="<?= $h($hosted['csrf']) ?>">
        <button type="submit" class="menu-btn" data-busy="Signing out…">Sign out</button>
      </form>
      <?php else: ?>
      <a href="<?= $creditsHref ?>"><?= $h($creditsLabel) ?></a>
      <?php if ($local): ?><a href="/privacy">What leaves this machine</a><?php endif ?>
      <hr>
      <div class="head">Edition <span class="n"><?= $h($editionLabel) ?></span></div>
      <?php if ($local): ?>
      <form method="post" action="/logout" class="menu-form">
        <input type="hidden" name="_csrf" value="<?= $h($localCsrf) ?>">
        <button type="submit" class="menu-btn" data-busy="Signing out…">Sign out</button>
      </form>
      <?php endif ?>
      <?php endif ?>
    </div>
  </span>
  </span>
</header>

<?php $saidOnPage = \App\Lib\Edition\Extensions::pages()->startNoticeShownOnPage(); ?>
<?php if ($hosted !== null && $hosted['blocked'] && !$saidOnPage): /* Home says it in the New search box, with Start off */ ?>
  <p class="msg warn verify-bar" role="alert">Your balance is used up, so no new run can start. <a href="/account">Top up to continue</a></p>
<?php endif ?>
<?php if ($hosted === null && !$hasProviderKey && !\App\Lib\Local\LocalSession::active()): ?>
  <?= $this->element('onboarding', ['signupUrl' => 'https://ujeebu.com/signup?ref=scourjet', 'pricingUrl' => 'https://ujeebu.com/pricing?ref=scourjet'], null, true) ?>
<?php endif ?>

<?php $mainTag = $panelBeside ? 'div' : 'main'; ?>
<<?= $mainTag ?> class="main" id="main-content" tabindex="-1">
  <?= $this->viewContent ?? '' ?>
</<?= $mainTag ?>>
<?php if ($hosted !== null): ?>
<footer class="auth-foot app-foot">
  <span>ScourJet is made by <a href="https://ujeebu.com" target="_blank" rel="noopener">Ujeebu</a>.</span>
  <a href="/why-scourjet">Why ScourJet</a>
  <?php if (($hosted['terms'] ?? '') !== ''): ?><a href="<?= $h($hosted['terms']) ?>" target="_blank" rel="noopener">Terms</a><?php endif ?>
  <?php if (($hosted['privacy'] ?? '') !== ''): ?><a href="<?= $h($hosted['privacy']) ?>" target="_blank" rel="noopener">Privacy</a><?php endif ?>
  <a href="/policy">Usage policy</a>
  <?php if (!empty($hosted['help'])): ?><a href="/help">Help</a><?php endif ?>
</footer>
<?php endif ?>

<!-- Confirm dialog for [data-confirm] forms and links, or window.sjConfirm(msg, onConfirm, {danger}) (sj.js). -->
<div id="sj-confirm" class="modal-wrap confirm-wrap" hidden>
  <div class="modal card confirm" role="dialog" aria-modal="true" aria-labelledby="sj-confirm-title" aria-describedby="sj-confirm-msg">
    <h3 id="sj-confirm-title">Are you sure?</h3>
    <p id="sj-confirm-msg"></p>
    <div class="actions end">
      <button type="button" class="btn ghost" id="sj-confirm-cancel">Cancel</button>
      <button type="button" class="btn" id="sj-confirm-ok">Confirm</button>
    </div>
  </div>
</div>

<!-- Apply this change: a change saved while a pass runs asks how to apply it (server-rendered into here, sj.js). -->
<div id="sj-apply"></div>

<!-- Toast: window.sjToast(msg, type) or an HX-Trigger 'sj:toast' header { message, type } (sj.js). -->
<div id="sj-toast" class="toast" role="status" hidden></div>
<!-- Notification toasts: sj.js polls /notifications and shows each new one here, on any page. -->
<div id="sj-ntoasts" class="ntoasts" role="status" aria-live="polite"></div>
<div id="sj-live" class="sr-only" role="status" aria-live="polite" aria-atomic="true"></div>
<?= $this->viewScripts ?? '' ?>
</body>
</html>

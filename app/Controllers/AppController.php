<?php

namespace App\Controllers;

use App\Lib\Harvester\Domain\WorkspaceContext;
use Taphra\RestController;

/**
 * Base controller for ScourJet HTML pages.
 *
 * Extends RestController (which extends Controller) so that header-emitting
 * helpers are buffered via RestController::$pendingHeaders and propagated
 * correctly by ControllerDispatchMiddleware in both web and CLI (test) contexts.
 *
 * RestController extends Controller, so all view-rendering methods (render(),
 * renderPartial(), renderElement(), etc.) are available without modification.
 */
class AppController extends RestController
{
    /** The live stream, written for nginx and Cloudflare in front (Production\EventStream). */
    protected function sse(\Generator|\Closure $source): never
    {
        \App\Lib\Production\EventStream::send($source);
        exit(0);
    }

    /**
     * Resolve the WorkspaceContext for this request.
     *
     * As AppRestController::resolveWorkspace(): hosted, the session's workspace; self-hosted, the one
     * default workspace (no header names another).
     */
    protected function resolveWorkspace(): WorkspaceContext
    {
        // Hosted: the signed-in session's workspace, never a header (HostedGate drops it).
        if (\App\Lib\Account\Edition::isHosted()) {
            $ws = \App\Lib\Edition\Extensions::accounts()->workspaceId();
            if ($ws === null) { throw new \Taphra\Exceptions\NotFoundException('Not signed in'); }
            return new WorkspaceContext($ws, 'cloud');
        }
        // Self-hosted: the one default workspace; no request names another (review 13: no X-Workspace-Id is trusted).
        return WorkspaceContext::default();
    }

    /**
     * Resolve the edition string for this workspace.
     *
     * Checks SCOURJET_EDITION env var first; falls back to the workspace plan.
     * Anything that is not 'cloud' normalises to 'community'.
     */
    public function edition(): string
    {
        if (\App\Lib\Account\Edition::isHosted()) { return 'cloud'; }
        $e = getenv('SCOURJET_EDITION') ?: $this->resolveWorkspace()->plan;
        return $e === 'cloud' ? 'cloud' : 'community';
    }

    /**
     * Returns true when the current edition is 'community'.
     */
    public function isCommunity(): bool
    {
        return $this->edition() === 'community';
    }

    /**
     * Render a named view inside the app shell layout and return the HTML string.
     *
     * Sets each key in $vars as a public controller property (so templates can
     * access them as local variables), then calls render() with output:false so
     * the PSR-15 pipeline emits the string exactly once via $response->getBody().
     *
     * Also sets $this->edition / $this->isCommunity on every page so the layout
     * badge and views can gate SaaS-only features.
     *
     * render() now only caches output when an action has a real rule in cache.yml
     * (ttl > 0 or invalidation events) - see Taphra's Cache::getActionCacheRules /
     * CacheRules::isActive. With no rule (the default), pages render fresh every
     * request; to opt a page INTO caching, add a cache.yml entry for it.
     *
     * @param  string $view  View name relative to app/Views/<controller>/ (without .tpl.php)
     * @param  array  $vars  Additional template variables
     * @return string        Rendered HTML
     */
    protected function page(string $view, array $vars = []): string
    {
        // Explicitly set 200 so that any prior http_response_code() call
        // (e.g. from a redirect in the same test run) does not bleed through
        // into this response. ControllerDispatchMiddleware reads http_response_code()
        // after the action returns, so we must reset it before rendering.
        http_response_code(200);

        // Expose edition/isCommunity to the layout and every view.
        $this->edition     = $this->edition();
        $this->isCommunity = $this->isCommunity();

        // Credit balance (cache-only peek — never blocks the page on a fetch) +
        // the onboarding flag (no data-provider key configured yet).
        $wid = $this->resolveWorkspace()->id;
        if (\App\Lib\Account\Edition::isHosted()) {
            // Hosted: the account's one balance from the billing provider; the key is server-held.
            $this->hosted  = \App\Lib\Edition\Extensions::pages()->shell();
            $credits = ['hasKey' => true, 'remaining' => $this->hosted['credits'], 'used' => null, 'quota' => null, 'stale' => $this->hosted['credits'] === null];
        } else {
            $credits = (new \App\Lib\Credits\CreditsService())->peek($wid);
        }
        $this->credits         = $credits;
        // Self-hosted, a way to read pages from another provider (the built-in fetcher) counts too: no "Add key".
        $this->hasProviderKey  = $credits['hasKey'] || (!\App\Lib\Account\Edition::isHosted() && !in_array('pages', \App\Lib\Local\LocalKeys::missing(), true));

        // In-app notification feed for the nav bell (unseen and unread counts + recent items). One that asked
        // for a decision made since, by any path, shows as handled (DecisionNotices).
        $this->notifications = $this->notificationFeed($wid);
        // The searches planning or running now, for the top bar's "2 running" (sj.js keeps it current
        // from the bell's poll).
        $this->runningNow = $this->runningCount();

        foreach ($vars as $k => $v) {
            $this->$k = $v;
        }
        return $this->render($view, 'app', false);
    }

    /** How many of the workspace's searches plan or run now (SearchListing::runningCount); 0 when it can't be read. */
    protected function runningCount(): int
    {
        try {
            return (new \App\Lib\Harvester\Service\SearchListing(\App\Lib\Harvester\Service\RunServiceProvider::resolve()))->runningCount($this->resolveWorkspace());
        } catch (\Throwable $e) {
            error_log('SJ running count skipped: ' . $e->getMessage());
            return 0;
        }
    }

    /**
     * The bell's feed for the workspace, after settling the notifications that asked for a decision
     * since made (DecisionNotices::reconcile: the search moved on, or, self-hosted, the key has
     * credits again for an out-of-credits one). $onScreen: the search whose page is open in view;
     * the decision it shows counts as read (not handled).
     *
     * @return array{unseen:int, unread:int, items:list<array<string,mixed>>}
     */
    protected function notificationFeed(string $wid, string $onScreen = ''): array
    {
        $store = new \App\Lib\Notify\NotificationStore();
        try {
            $searchOf = \App\Lib\Notify\DecisionNotices::searchOf($wid);
            if ($onScreen !== '') { \App\Lib\Notify\DecisionNotices::onScreen($store, $wid, $onScreen, $searchOf); }
            \App\Lib\Notify\DecisionNotices::reconcile($store, $wid, $searchOf, self::balanceCovers($wid));
        } catch (\Throwable $e) {
            error_log('SJ settling notifications failed: ' . $e->getMessage());
        }
        return $store->feed($wid);
    }

    /**
     * Self-hosted: whether the provider key has credits again, asked only for an open
     * out-of-credits notification (its search stopped when the key's cached balance reached zero:
     * above zero now, a pass can start). Cache only, never a fetch. Hosted: null, not asked on a
     * page: whether a pass is covered depends on its estimate, read only after a paid top-up
     * (AccountController::topupOutcome).
     *
     * @return (\Closure(string):bool)|null
     */
    protected static function balanceCovers(string $wid): ?\Closure
    {
        if (\App\Lib\Account\Edition::isHosted()) { return null; }
        return static function (string $datasetId) use ($wid): bool {
            $c = (new \App\Lib\Credits\CreditsService())->peek($wid);
            return !empty($c['hasKey']) && is_numeric($c['remaining'] ?? null) && $c['remaining'] > 0;
        };
    }

    /**
     * Issue a 302 redirect and return an empty body (the PSR-15 pipeline sends
     * the Location header and stops rendering). Shared by all HTML controllers.
     */
    protected function redirectTo(string $url): string
    {
        http_response_code(302);
        $this->header('Location', $url);
        return '';
    }
}

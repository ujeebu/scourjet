<?php

namespace App\Controllers;

use App\Lib\Clock;
use App\Lib\Engine\Thresholds;
use App\Lib\Harvester\Service\{RowsOut, RunServiceProvider};
use App\Lib\Production\ClientAddress;
use App\Lib\Share\{FrozenCopy, PublicPages, ShareLimits, ShareStore};
use Taphra\Exceptions\NotFoundException;

/**
 * Share links (design section 4). The owner's side, the workbook's Share dialog (HTMX, its body only): the preview of what
 * a link shows (FrozenCopy), Create link, then the link with Copy, and the search's links with Update and Revoke. Only the
 * search's own workspace: hosted, OwnershipGate answers another's search "not found" before this runs, and each action
 * checks the link is this search's and this workspace's (ShareStore). The visitor's side, GET /s/<token>: the frozen copy as
 * a read-only page anyone with the link opens without an account, never indexed, with its own layout and no script that
 * could reach a session (public.lyt.php); a revoked, expired, unknown or malformed token answers 404 "This link no longer
 * works", and a client past share.views_per_minute 429. No link is made or updated while the search plans, nor of a search
 * with no row (RowsOut): 409 and the words, as Export; Revoke never waits.
 */
class ShareController extends AppController
{
    use InFlightGuard;

    /** GET /datasets/{id}/share: the dialog's body. */
    public function dialog(string $id): string
    {
        return $this->dialogBody($this->ownSearch($id), '', ['', '']);
    }

    /** POST /datasets/{id}/share: a new link to a frozen copy of the search. */
    public function create(string $id): string
    {
        $id = $this->ownSearch($id);
        $ws = $this->resolveWorkspace()->id;
        $limits = ShareLimits::installed();
        if (!$limits->mayCreate($ws)) {
            $n = (int) Thresholds::get('share.links_per_day');
            return $this->dialogBody($id, '', ['err', 'You made ' . $n . ' links today. Try again tomorrow.'], 429);
        }
        $made = null;
        if (($why = $this->copyRefused($id, $made)) !== '') { return $this->rowsOutRefused($id, $why); }
        if ($made['copy'] === null) {
            return $this->dialogBody($id, '', ['', ''], 422);
        }
        $rec = ShareStore::installed()->create($id, $ws, $made['copy'], Clock::now(), (int) Thresholds::get('share.days'));
        $limits->created($ws);
        \App\Lib\Edition\Extensions::pages()->productEvent('share', ['ws' => $ws, 'dataset' => $id]);   // for the admin pages (hosted)
        return $this->dialogBody($id, (string) $rec['token'], ['', ''], 200, $made);
    }

    /** POST /datasets/{id}/share/{token}/update: the link shows the search as it is now, and works share.days more. */
    public function refresh(string $id, string $token): string
    {
        $id = $this->ownSearch($id);
        $made = null;
        if (($why = $this->copyRefused($id, $made)) !== '') { return $this->rowsOutRefused($id, $why); }
        if ($made['copy'] === null) {
            return $this->dialogBody($id, '', ['', ''], 422);
        }
        $rec = ShareStore::validToken($token)
            ? ShareStore::installed()->update($token, $this->resolveWorkspace()->id, $id, $made['copy'], Clock::now(), (int) Thresholds::get('share.days'))
            : null;
        if ($rec === null) { throw new NotFoundException('Not found'); }
        return $this->dialogBody($id, '', ['ok', 'Link updated.'], 200, $made);
    }

    /** POST /datasets/{id}/share/{token}/revoke: the link stops working for good. */
    public function revoke(string $id, string $token): string
    {
        $id = $this->ownSearch($id);
        if (!ShareStore::validToken($token) || !ShareStore::installed()->revoke($token, $this->resolveWorkspace()->id, $id, Clock::now())) {
            throw new NotFoundException('Not found');
        }
        return $this->dialogBody($id, '', ['ok', 'Link revoked.']);
    }

    /** GET /s/{token}: the shared copy, read-only. */
    public function show(string $token): string
    {
        $this->header('X-Robots-Tag', 'noindex, nofollow');
        if (($wait = ShareLimits::installed()->viewWait(ClientAddress::of())) > 0) {
            $this->header('Retry-After', (string) $wait);
            return $this->publicPage('gone', ['title' => 'Too many views', 'text' => 'Too many views from here just now. Try again in a minute.'], 429);
        }
        $store = ShareStore::installed();
        $rec = ShareStore::validToken($token) ? $store->live($token, Clock::now()) : null;
        // A search its owner deleted takes its links with it: nothing is left to revoke them from.
        if ($rec !== null && !RunServiceProvider::resolve()->datasetExists((string) $rec['dataset'])) { $rec = null; }
        if ($rec === null) {
            return $this->publicPage('gone', ['title' => 'This link no longer works', 'text' => 'Its owner may have revoked it, or it expired. Ask them for a new link.'], 404);
        }
        $store->view($token, Clock::now());
        $copy = (array) $rec['copy'];
        $url = PublicPages::base() . '/s/' . $token;
        return $this->publicPage('show', [
            'copy' => $copy,
            'title' => (string) ($copy['request'] ?? ''),
            'ownSearch' => PublicPages::ownSearchHref((string) ($copy['request'] ?? '')),
            'report' => PublicPages::reportHref($url),
            'maxRows' => (int) Thresholds::get('share.max_rows'),
        ]);
    }

    /**
     * A public page in its own layout (no app shell, no session data, one script), never indexed.
     * @param array<string, mixed> $pv the page's values (an array: the framework would escape a string property)
     */
    private function publicPage(string $view, array $pv, int $status = 200): string
    {
        http_response_code($status);
        $this->header('X-Robots-Tag', 'noindex, nofollow');
        $this->viewTitle = trim((string) ($pv['title'] ?? '')) !== '' ? mb_substr(trim((string) $pv['title']), 0, 80) . ' · ScourJet' : 'ScourJet';
        $this->pv = $pv + ['robots' => 'noindex, nofollow', 'canonical' => '', 'jsonLd' => ''];
        $html = (string) $this->render($view, 'public', false);
        http_response_code($status);
        return $html;
    }

    /**
     * Why no link may be made or updated now (RowsOut: the search plans, or it has no row), '' when one may; $made is then
     * the frozen copy, made once the planning is known to be over (its rows are the ones counted).
     * @param ?array{copy: ?array<string, mixed>, refusal: string} $made
     */
    private function copyRefused(string $id, ?array &$made): string
    {
        $svc = RunServiceProvider::resolve();
        return RowsOut::refusal($svc, $id, static function () use ($svc, $id, &$made): int {
            $made = FrozenCopy::of($svc, $id, (int) Thresholds::get('share.max_rows'), Clock::now());
            return $made['refusal'] === FrozenCopy::EMPTY ? 0 : 1;
        });
    }

    /** The dataset id when it is a search of the signed-in workspace (self-hosted: the install's); "not found" otherwise. */
    private function ownSearch(string $id): string
    {
        if (preg_match(DatasetController::ID_PATTERN, $id) !== 1) { throw new NotFoundException('Not found'); }
        $svc = RunServiceProvider::resolve();
        try {
            $ds = $svc->getDataset($id);
        } catch (\Throwable) {
            throw new NotFoundException('Not found');
        }
        if ($ds->workspaceId !== $this->resolveWorkspace()->id) { throw new NotFoundException('Not found'); }
        return $id;
    }

    /**
     * The dialog's body: the preview (or why the search is not shared), the link just made with Copy, the search's links.
     * @param array{0: string, 1: string} $msg [level, text] @param ?array{copy: ?array<string, mixed>, refusal: string} $preview
     */
    private function dialogBody(string $id, string $made, array $msg, int $status = 200, ?array $preview = null): string
    {
        $made2 = $preview ?? FrozenCopy::of(RunServiceProvider::resolve(), $id, (int) Thresholds::get('share.max_rows'), Clock::now());
        $html = (string) $this->renderPartial('_dialog', ['sd' => [
            'id' => $id,
            'copy' => $made2['copy'],
            'refusal' => FrozenCopy::refusalText($made2['refusal']),
            'made' => $made,
            'base' => PublicPages::base(),
            'links' => ShareStore::installed()->forDataset($id, $this->resolveWorkspace()->id, Clock::now()),
            'msg' => $msg,
            'maxRows' => (int) Thresholds::get('share.max_rows'),
        ]], false);
        http_response_code($status);
        return $html;
    }
}

<?php

namespace App\Controllers;

use App\Lib\Harvester\Service\{InFlight, RowsOut, RunService};

/**
 * One change to a search at a time, for the controllers that change one from its page (docs/ui/in-flight-actions.md): the
 * action runs holding the search's change (InFlight::take), or it is refused while the search plans or another change is on its
 * way, with the reason in plain words: 409 and the words for HTMX (sj.js toasts them, the composer keeps its text), 409 and
 * {error: "busy", message} for JSON, and a page post goes back to the search, which says it (?err=, DatasetErrors).
 */
trait InFlightGuard
{
    /**
     * @param \Closure(): string $action
     * @param string $kind InFlight::KIND_MESSAGE for a message of the command center, else KIND_CHANGE
     */
    private function oneChange(RunService $svc, string $id, \Closure $action, string $kind = InFlight::KIND_CHANGE): string
    {
        $why = '';
        $hold = (new InFlight($svc))->take($id, $kind, $why);
        if ($hold === null) { return $this->busyAnswer($id, $why); }
        try {
            return $action();
        } finally {
            $hold->release();
        }
    }

    /** The answer to a change refused for $why (InFlight's reasons). */
    private function busyAnswer(string $id, string $why): string
    {
        $json = str_contains((string) ($_SERVER['HTTP_ACCEPT'] ?? ''), 'application/json');
        if (!$this->isHtmx() && !$json) {
            return $this->redirectTo('/datasets/' . rawurlencode($id) . '?err=' . InFlight::code($why));
        }
        http_response_code(409);
        if (!$this->isHtmx()) {
            $this->header('Content-Type', 'application/json; charset=utf-8');
            return (string) json_encode(['error' => 'busy', 'message' => $why], JSON_UNESCAPED_UNICODE);
        }
        $this->header('Content-Type', 'text/plain; charset=utf-8');
        return $why;
    }

    /**
     * The answer to rows refused going out for $why (RowsOut: the search plans, or there is no row): 409 and the words as plain
     * text (sj.js toasts them, Copy all says them); a browser following an export link, or a form without its script (a
     * navigation), goes back to the search, which says it (?err=, DatasetErrors).
     */
    private function rowsOutRefused(string $id, string $why): string
    {
        if (strtolower((string) ($_SERVER['HTTP_SEC_FETCH_MODE'] ?? '')) === 'navigate') {
            return $this->redirectTo('/datasets/' . rawurlencode($id) . '?err=' . RowsOut::code($why));
        }
        http_response_code(409);
        $this->header('Content-Type', 'text/plain; charset=utf-8');
        return $why;
    }
}

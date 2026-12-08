<?php
namespace App\Lib\Notify;

use App\Lib\Settings\SettingsStore;

/**
 * Routes run-lifecycle events to the channels configured per workspace in
 * Settings → Notifications. Email goes out via Mailer (SMTP); a webhook/Slack URL
 * gets a JSON POST, to a public address only (Net\OutboundUrl, checked again at each call and
 * pinned). Best-effort and self-contained: never throws into the run.
 *
 * Event keys match the settings form: run_complete, needs_decision, run_failed, cap_halt,
 * plateau. Every event is also recorded in-app (the bell and the page toasts), whatever the
 * routing says: that feed is how the app itself tells the user.
 */
final class NotificationService
{
    /**
     * @param (\Closure(string, array<int, mixed>): void)|null $send test seam: sends the webhook's POST with these curl
     *        options (the guard's pin and the request); null: curl
     */
    public function __construct(
        private readonly SettingsStore $settings,
        private readonly Mailer $mailer,
        private readonly ?NotificationStore $inapp = null,
        private readonly ?\Closure $send = null,
    ) {}

    /**
     * @param array<string,mixed> $dataset Dataset::toArray()
     * @param array<string,mixed> $run     Run::toArray()
     */
    public function notifyRunEvent(string $event, array $dataset, array $run): void
    {
        $wid = (string) ($dataset['workspaceId'] ?? 'default');
        // On-screen first, and always: the bell and the page toasts are the app's own record of
        // what happened, so they don't wait on (or depend on) the email/webhook routing below.
        // One that asks for a decision the search no longer waits on (the person was quicker than
        // the announcement) is not added: there is nothing left to ask.
        try {
            $record = self::inappRecord($event, $dataset, $run);
            $search = is_array($dataset['search'] ?? null) ? $dataset['search'] : null;
            $answered = isset($record['decision']) && $search !== null && isset($search['id'])
                && DecisionNotices::open($search) !== [(string) $record['searchId'], (string) $record['decision']];
            if (!$answered) { $this->inapp?->add($wid, $record); }
        } catch (\Throwable $e) {
            error_log('SJ in-app notify failed: ' . $e->getMessage());
        }
        try {
            $n   = $this->settings->get($wid)['notifications'] ?? [];
            $channels = (array) ($n['events'][$event] ?? []);
            if ($channels === []) {
                return;
            }

            [$subject, $html, $text] = $this->compose($wid, $event, $dataset, $run);

            if (in_array('email', $channels, true)) {
                $to = trim((string) ($n['email'] ?? ''));
                if ($to !== '') {
                    $this->mailer->send(Mailer::configFor($this->settings, $wid), $to, $subject, $html, $text);
                }
            }
            if (in_array('slack', $channels, true) || in_array('webhook', $channels, true)) {
                $url = trim((string) ($n['webhook'] ?? ''));
                if ($url !== '') {
                    $this->postWebhook($url, $event, $subject, $dataset, $run);
                }
            }
        } catch (\Throwable $e) {
            error_log('SJ notify failed: ' . $e->getMessage());
        }
    }

    /**
     * Something the person should know about a search that asks nothing of them (a mark's reason the usage policy left out):
     * in the bell only, never mailed. Best effort. @param array<string, mixed> $dataset
     */
    public function notice(array $dataset, string $title, string $line): void
    {
        try {
            $name = (string) ($dataset['name'] ?? '') !== ''
                ? \App\Lib\Harvester\Service\SearchCopy::searchName((string) $dataset['name'], (string) ($dataset['objective'] ?? ''))['short'] : 'Your search';
            $this->inapp?->add((string) ($dataset['workspaceId'] ?? 'default'), ['event' => 'notice', 'kind' => 'notice', 'title' => $title,
                'body' => $name . ': ' . $line, 'datasetId' => (string) ($dataset['id'] ?? ''), 'name' => $name]);
        } catch (\Throwable $e) {
            error_log('SJ in-app notice failed: ' . $e::class);
        }
    }

    /**
     * A search's state changed (DatasetRecords reports every change of `search`, after its lock):
     * when it waited on a decision and no longer does, the notifications that asked for it are
     * resolved, saying how (DecisionNotices::transition). $after null: the dataset was deleted.
     * Best effort: it never throws into the change.
     *
     * @param array<string,mixed>      $before the search before (SearchState::toArray(), or [])
     * @param array<string,mixed>|null $after  the search after
     */
    public function searchChanged(string $wid, string $datasetId, array $before, ?array $after): void
    {
        if ($this->inapp === null) { return; }
        try {
            $open = DecisionNotices::open($before);
            if ($open === null) { return; }
            $how = DecisionNotices::transition($open[1], $open[0], $after);
            if ($how !== null) { $this->inapp->resolve($wid, $datasetId, $open[0], $open[1], $how); }
        } catch (\Throwable $e) {
            error_log('SJ resolving a decision notification failed for ' . $datasetId . ': ' . $e->getMessage());
        }
    }

    /**
     * The bell's record of an event: a short title, one line naming the search and its rows,
     * the search to link to, and its kind (finished | decision | stopped | failed) for the pill.
     * One that asks for a decision of a search (DecisionNotices) also keeps the search's id, the
     * decision and the search's name, so it can be resolved once the decision is made.
     *
     * @return array{event:string, kind:string, title:string, body:string, datasetId:string, name:string, searchId?:string, decision?:string}
     */
    public static function inappRecord(string $event, array $dataset, array $run): array
    {
        $name    = (string) ($dataset['name'] ?? '') !== ''
            ? \App\Lib\Harvester\Service\SearchCopy::searchName((string) $dataset['name'], (string) ($dataset['objective'] ?? ''))['short']
            : 'Your search';
        $summary = (array) ($run['summary'] ?? []);
        $rows    = (int) ($summary['newRows'] ?? 0);
        // "33 rows, 8 confirmed" (ResultRows), when the summary counts the confirmed ones (a search's end does).
        $rowsTxt = \App\Lib\Harvester\Service\ResultRows::said($rows, isset($summary['confirmedRows']) ? (int) $summary['confirmedRows'] : null);
        $why     = \App\Lib\Harvester\Service\SearchCopy::stopReason(isset($summary['stopReason']) ? (string) $summary['stopReason'] : null);
        // A pass that read no page says why in plain words, before any stop reason.
        if (is_string($summary['zeroPages'] ?? null) && trim($summary['zeroPages']) !== '') { $why = trim($summary['zeroPages']); }
        // The decision it asks for, when it is a search's (its passes carry the search's id; the
        // plan-ready card's is the dataset's search as it is announced).
        // A column no result has a value in (a criterion's column nothing could read): said plainly after the rest.
        $empty = \App\Lib\Harvester\Service\ResultRows::emptySentence(array_values(array_filter((array) ($summary['emptyColumns'] ?? []), 'is_string')));
        $decision = DecisionNotices::ofEvent($event, $summary);
        $searchId = (string) ($summary['search_id'] ?? ($event === 'plan_ready' ? ($dataset['search']['id'] ?? '') : ''));
        if ($searchId === '') { $decision = null; }
        [$kind, $title, $line] = match (true) {
            $event === 'needs_decision' => ['decision', 'Your search needs a decision', "Paused at {$rowsTxt}. Open it to keep going or stop."],
            $event === 'plan_ready'     => ['decision', 'Your plan is ready', 'Nothing has run yet. Open it to check the plan and Proceed.'],
            $event === 'run_failed'     => ['failed', 'Your search stopped on an error', $why !== '' ? $why . '.' : 'It stopped before it could finish.'],
            // Out of credits, a search's: it needs the person (top up, then Retry), and says so.
            $decision === DecisionNotices::TOP_UP => ['decision', "You're out of credits", "Stopped at {$rowsTxt}. Top up, then Retry to carry on."],
            $event === 'cap_halt'       => ['stopped', 'Your search stopped', "Stopped at {$rowsTxt}." . ($why !== '' ? ' ' . $why . '.' : '') . ($empty !== '' ? ' ' . $empty : '')],
            default                     => ['finished', 'Your search finished', "Found {$rowsTxt}." . ($why !== '' ? ' ' . $why . '.' : '') . ($empty !== '' ? ' ' . $empty : '')],
        };
        return [
            'event'     => $event,
            'kind'      => $kind,
            'title'     => $title,
            'body'      => $name . ': ' . $line,
            'datasetId' => (string) ($dataset['id'] ?? ''),
            'name'      => $name,
        ] + ($decision !== null ? ['searchId' => $searchId, 'decision' => $decision] : []);
    }

    /** @return array{0:string,1:string,2:string} [subject, html, text] */
    private function compose(string $wid, string $event, array $dataset, array $run): array
    {
        $appUrl = (string) ((Mailer::configFor($this->settings, $wid)['app_url'] ?? '') ?: (getenv('SJ_APP_URL') ?: ''));
        $m = (new EmailBuilder($appUrl, EmailBuilder::editionLinks()))->build($event, $dataset, $run);
        return [$m['subject'], $m['html'], $m['text']];
    }

    private function postWebhook(string $url, string $event, string $subject, array $dataset, array $run): void
    {
        $payload = json_encode([
            'text'    => $subject,                       // Slack-compatible
            'event'   => $event,
            'dataset' => ['id' => $dataset['id'] ?? '', 'name' => $dataset['name'] ?? ''],
            'run'     => ['cycle' => $run['cycle'] ?? 0, 'status' => $run['status'] ?? '', 'summary' => $run['summary'] ?? []],
        ]);
        if ($this->send === null) { \App\Lib\Net\NoNetwork::check($url, 'the notification webhook'); }
        // Checked again now, not only when it was saved: the name is looked up afresh and every address it gives must be
        // public, and the call goes only to those addresses (no lookup of curl's own, no redirect): a name that turned to
        // a private address since (DNS rebinding), or an address saved before the check existed, is not called.
        $checked = \App\Lib\Net\OutboundUrl::inspect($url);
        if ($checked['why'] !== null) {
            error_log('SJ notify: the notification webhook was not called: ' . $checked['why']);   // never the address: it is a secret
            return;
        }
        $options = \App\Lib\Net\OutboundUrl::curlOptions($checked) + [
            CURLOPT_POST           => true,
            CURLOPT_POSTFIELDS     => $payload,
            CURLOPT_HTTPHEADER     => ['Content-Type: application/json'],
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 4,
            CURLOPT_TIMEOUT        => 8,
        ];
        if ($this->send !== null) { ($this->send)($url, $options); return; }
        \App\Lib\Net\NoNetwork::check($url, 'the notification webhook');
        $ch = curl_init($url);
        curl_setopt_array($ch, $options);
        curl_exec($ch);
        curl_close($ch);
    }
}

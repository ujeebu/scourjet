<?php
namespace App\Lib\Harvester\Service;

/**
 * Details, Activity, "What happened": a search's run events as short plain sentences a person
 * reads in a few seconds. Presentation only: the engine's events are stored and logged as they
 * are (the Log tab shows them as written, through LogRedactor); this reads them and says them.
 *
 * - Sites by host name only ("tenders.example", a leading "www." dropped), never a URL or a query
 *   string; entity names cut at 40 characters.
 * - Repetition grouped: the pages read on one site in a row become one line ("Read listings.example,
 *   4 pages: 12 new rows"), a burst of per-row detail lookups one line per batch, consecutive web
 *   searches one line. Each line keeps the time of its first event; the order stays oldest first.
 * - Bookkeeping hidden (a page that repeats, the recording's own notes, a site search parameter
 *   it ignored); errors kept, in plain words.
 * - Anything it does not know is said in a safe generic sentence: never a raw URL or JSON.
 *
 * Event kinds (the engine's message formats, PassEvents::emit and its callers):
 *   progress  search: <query>                                  CampaignStepper
 *             search results resolved: N more sources           CampaignStepper
 *             discovering <url>, page N (K found)               SourceDiagnostics::page (older runs: "<url> — page N")
 *             page N of <host>: X new[, M merged]               PagePipeline
 *             scoring: A of B rows passed the gate              PagePipeline
 *             rows past the gate: N; stored S...; not stored: <cause> n...   PagePipeline (RowFates; hidden here, the Log shows it)
 *             enriching: <entity>                               PagePipeline
 *             enrichment paused (budget) | (deadline): ...      PagePipeline
 *             read N detail pages on <host>[ (R revealed)]: F fields filled   DetailReads
 *             revealed N single-record pages on <host>: F fields filled        DetailReads
 *             found N earlier rows' own pages on <host> in saved listing pages  DetailReads
 *             filling gaps: F fields filled on R rows           GapFillRounds
 *             filling <columns> for the existing rows           CampaignOrchestrator
 *             evaluating: proposing next queries                CampaignOrchestrator
 *             source diagnostics: N blocked/empty (likely anti-bot): h1, h2; M had candidates but 0 rows: h3
 *               (split by the sites' own errors in the same Activity: refused vs gave nothing usable)
 *   error     discover failed for <host>[ (via)]: <provider answer>          SourceDiagnostics
 *             search failed for <query>: <provider answer>      SourceDiagnostics
 *   notice    sentences written for people (PassEvents::notice and the HTTP layer); cleaned of URLs,
 *             JSON, regexes and column keys, a few rewritten, a few hidden.
 */
final class ActivityFeed
{
    /** Lines shown before the rest fold under "Show all" (brand guide: lists that grow are capped). */
    public const SHOWN = 25;

    private const NAME_MAX = 40;
    private const QUERY_MAX = 60;

    /**
     * @param list<array<string,mixed>> $events RunEvent::toArray(), oldest first
     * @return list<array{ts:string, text:string, kind:string}> oldest first; kind: step | note | error
     */
    public static function lines(array $events): array
    {
        $out = [];
        $block = null;      // the site being read: pages, new, merged, left out
        $lookups = null;    // a burst of per-row detail lookups
        $searches = null;   // consecutive web searches
        $held = [];         // notes and errors said while a site block is open: after its line

        $flushLookups = static function () use (&$lookups, &$out): void {
            if ($lookups === null) { return; }
            $n = $lookups['n'];
            $out[] = ['ts' => $lookups['ts'], 'kind' => 'step', 'text' => 'Looked up details for ' . self::count($n, 'row', 'rows')
                . ($n > 1 ? ', such as ' . $lookups['first'] : ': ' . $lookups['first'])];
            $lookups = null;
        };
        $flushSearches = static function () use (&$searches, &$out): void {
            if ($searches === null) { return; }
            $n = count($searches['q']);
            $out[] = ['ts' => $searches['ts'], 'kind' => 'step', 'text' => $n === 1
                ? 'Searched the web for "' . $searches['q'][0] . '"'
                : 'Searched the web: ' . $n . ' searches, such as "' . $searches['q'][0] . '"'];
            $searches = null;
        };
        $flushBlock = static function () use (&$block, &$out, &$held, $flushLookups): void {
            // A site that failed and gave nothing: its error line says it, not "nothing new" as well.
            $failed = $block !== null && $block['new'] === 0 && $block['merged'] === 0
                && array_filter($held, static fn(array $l): bool => $l['kind'] === 'error' && str_contains($l['text'], 'read ' . $block['host'] . '.')) !== [];
            if ($failed) { $block = null; }
            if ($block !== null) {
                $p = max(1, $block['pages']);
                $found = $block['new'] > 0
                    ? self::count($block['new'], 'new row', 'new rows') . ($block['merged'] > 0 ? ', ' . self::count($block['merged'], 'already found', 'already found') : '')
                    : ($block['merged'] > 0 ? self::count($block['merged'], 'row already found', 'rows already found') : 'nothing new');
                $out[] = ['ts' => $block['ts'], 'kind' => 'step',
                    'text' => 'Read ' . $block['host'] . ($p > 1 ? ', ' . $p . ' pages' : '') . ': ' . $found
                        . ($block['left'] > 0 ? ' (' . self::count($block['left'], 'entry', 'entries') . ' did not match)' : '')];
                $block = null;
            }
            $flushLookups();
            foreach ($held as $l) { $out[] = $l; }
            $held = [];
        };

        $errors = [];      // host => its last error text, to tell a site that refused us from one that gave nothing
        $checked = null;   // the last "Checked N rows" line said on its own: [its index in $out, the rows checked, those the gate kept]
        foreach ($events as $e) {
            $msg = trim((string) ($e['message'] ?? ''));
            if ($msg === '') { continue; }
            $ts = (string) ($e['ts'] ?? '');
            $type = (string) ($e['type'] ?? 'progress');

            if ($type === 'error') {
                if (preg_match('/^discover failed for (\S+?)(?: \([^)]*\))?: (.*)$/s', $msg, $m)) { $errors[self::host($m[1])] = $m[2]; }
                $line = ['ts' => $ts, 'kind' => 'error', 'text' => self::error($msg)];
                if ($block !== null) { $held[] = $line; } else { $flushSearches(); $flushLookups(); $out[] = $line; }
                continue;
            }
            if ($type === 'notice') {
                $text = self::notice($msg);
                if ($text === null) { continue; }
                $line = ['ts' => $ts, 'kind' => 'note', 'text' => $text];
                if ($block !== null) { $held[] = $line; } else { $flushSearches(); $flushLookups(); $out[] = $line; }
                continue;
            }

            // Pages of a site: one block per site read in a row.
            if (preg_match('/^discovering (\S+?),? (?:(?:—|-) )?page \S+ \((\d+) found\)$/u', $msg, $m)) {
                $host = self::host($m[1]);
                if ($block === null || $block['host'] !== $host) {
                    $flushBlock(); $flushSearches();
                    $block = ['ts' => $ts, 'host' => $host, 'pages' => 0, 'new' => 0, 'merged' => 0, 'left' => 0];
                }
                $block['pages']++;
                continue;
            }
            if (preg_match('/^page \d+ of (\S+): (\d+) new(?:, (\d+) merged)?$/i', $msg, $m)) {   // "Page 2 of x: ..." (and its older "page 2 of x")
                $host = self::host($m[1]);
                if ($block === null || $block['host'] !== $host) {
                    $flushBlock(); $flushSearches();
                    $block = ['ts' => $ts, 'host' => $host, 'pages' => 1, 'new' => 0, 'merged' => 0, 'left' => 0];
                }
                $block['new'] += (int) $m[2];
                $block['merged'] += (int) ($m[3] ?? 0);
                continue;
            }
            if (preg_match('/^scoring: (\d+) of (\d+) rows passed the gate$/', $msg, $m)) {
                if ($block !== null) { $block['left'] += max(0, (int) $m[2] - (int) $m[1]); continue; }
                $flushSearches(); $flushLookups();
                $kept = (int) $m[1]; $all = (int) $m[2];
                $out[] = ['ts' => $ts, 'kind' => 'step', 'text' => self::checkedLine($all, $kept)];
                $checked = [count($out) - 1, $all, $kept];
                continue;
            }
            // What became of the rows past the gate (RowFates, bookkeeping the Log shows): the rows the row check, or one of
            // the request's checks, left out after the gate were not kept either. The line that said they were says so.
            if (($fates = \App\Lib\Harvester\Campaign\RowFates::parse($msg)) !== null) {
                $left = (int) ($fates[\App\Lib\Harvester\Campaign\RowFates::ROW_CHECK] ?? 0) + (int) ($fates[\App\Lib\Harvester\Campaign\RowFates::FAILS_REQUEST] ?? 0);
                if ($block !== null) { $block['left'] += $left; continue; }
                if ($checked !== null && $left > 0) {
                    [$at, $all, $kept] = $checked;
                    $out[$at]['text'] = self::checkedLine($all, max(0, $kept - $left));
                }
                $checked = null;
                continue;
            }
            if (preg_match('/^enriching: (.+)$/s', $msg, $m)) {
                if ($lookups === null) { $lookups = ['ts' => $ts, 'n' => 0, 'first' => self::cut(self::clean($m[1]), self::NAME_MAX)]; }
                $lookups['n']++;
                continue;
            }
            if (preg_match('/^search: (\S+)$/', $msg, $m) && (str_contains($m[1], '://') || preg_match('/^[a-z0-9-]+(\.[a-z0-9-]+)*\.[a-z]{2,}(\/\S*)?$/i', $m[1]))) {
                // A site to walk (a seed or a listing), not a web search: its pages follow.
                $host = self::host(str_contains($m[1], '://') ? $m[1] : 'https://' . $m[1]);
                if ($block === null || $block['host'] !== $host) {
                    $flushBlock(); $flushSearches();
                    $block = ['ts' => $ts, 'host' => $host, 'pages' => 0, 'new' => 0, 'merged' => 0, 'left' => 0];
                }
                continue;
            }
            if (preg_match('/^search: (.+)$/s', $msg, $m)) {
                $flushBlock(); $flushLookups();
                if ($searches === null) { $searches = ['ts' => $ts, 'q' => []]; }
                $searches['q'][] = self::cut(self::clean($m[1]), self::QUERY_MAX);
                continue;
            }

            // Everything else closes what was being grouped.
            $flushBlock(); $flushSearches();
            $text = self::step($msg, $errors);
            if ($text !== null) { $out[] = ['ts' => $ts, 'kind' => 'step', 'text' => $text]; }
        }
        $flushBlock(); $flushSearches(); $flushLookups();
        return $out;
    }

    /**
     * Whether an error says the site refused automated visits (403, blocked, a captcha or bot
     * wall), as opposed to a site that answered and gave nothing usable.
     */
    public static function refusal(string $error): bool
    {
        return preg_match('/\b(403|forbidden|blocked|captcha|anti-?bot|access denied|bot protection|cloudflare)\b/i', $error) === 1;
    }

    /**
     * A progress line that stands alone; null when it is bookkeeping. $errors: host => its last
     * error, from the same Activity (null: not known, so the source summary stays neutral).
     * @param array<string,string>|null $errors
     */
    public static function step(string $msg, ?array $errors = null): ?string
    {
        if (preg_match('/^search results resolved: (\d+) more sources?$/', $msg, $m)) {
            return 'Search results gave ' . self::count((int) $m[1], 'more source', 'more sources') . ' to read';
        }
        if (preg_match('/^read (\d+) detail pages? on (\S+?)(?: \((\d+) revealed\))?: (\d+) fields? filled$/', $msg, $m)) {
            return 'Read ' . self::count((int) $m[1], 'entry page', 'entry pages') . ' on ' . self::host($m[2]) . ': ' . self::filled((int) $m[4]);
        }
        if (preg_match('/^revealed (\d+) single-record pages? on (\S+): (\d+) fields? filled$/', $msg, $m)) {
            return 'Opened hidden details on ' . self::count((int) $m[1], 'page', 'pages') . ' of ' . self::host($m[2]) . ': ' . self::filled((int) $m[3]);
        }
        if (preg_match("/^found (\\d+) earlier (?:row's|rows'|rows?) own pages on (\\S+) in saved listing pages$/", $msg, $m)) {
            return 'Matched ' . self::count((int) $m[1], 'earlier row', 'earlier rows') . ((int) $m[1] === 1 ? ' to its own page on ' : ' to their own pages on ') . self::host($m[2]);
        }
        if (preg_match('/^filling gaps: (\d+) fields? filled on (\d+) rows?$/', $msg, $m)) {
            return (int) $m[1] > 0
                ? 'Filled ' . self::count((int) $m[1], 'missing value', 'missing values') . ' on ' . self::count((int) $m[2], 'row', 'rows')
                : 'Looked for missing values on ' . self::count((int) $m[2], 'row', 'rows') . ': none found';
        }
        if (preg_match('/^filling (.+) for the existing rows$/', $msg, $m)) {
            return 'Filling ' . self::words(self::clean($m[1])) . ' for the rows already found';
        }
        if ($msg === 'evaluating: proposing next queries') { return 'Chose what to search next'; }
        if (self::notice($msg) === null) { return null; }   // older runs logged some bookkeeping as progress
        if ($msg === 'enrichment paused (budget)') { return 'Stopped looking up details: the credit limit was reached'; }
        if (str_starts_with($msg, 'enrichment paused (deadline)')) { return 'Stopped looking up details near the time limit: rows are saved as found'; }
        if (preg_match('/^source diagnostics\s*(?::|—|-)\s*(.+)$/u', $msg, $m)) {
            $parts = [];
            foreach (explode(';', $m[1]) as $part) {
                if (preg_match('/(\d+) blocked\/empty \(likely anti-bot\):\s*(.*)$/', trim($part), $p)) {
                    // The engine lumps sites that refused us with sites read fine that gave nothing.
                    // Their errors tell them apart; without them the sentence stays neutral.
                    $total = (int) $p[1];
                    if ($errors === null) {
                        $parts[] = self::count($total, 'site', 'sites') . ' gave nothing usable (some may block automated visits): ' . self::hosts($p[2], $total);
                        continue;
                    }
                    $named = array_values(array_filter(array_map(static fn(string $h): string => self::host(trim($h)), explode(',', $p[2])), static fn($h) => $h !== 'a site'));
                    $refused = array_values(array_filter($named, static fn(string $h): bool => isset($errors[$h]) && self::refusal($errors[$h])));
                    $empty = array_values(array_diff($named, $refused));
                    if ($refused !== []) {
                        $parts[] = self::count(count($refused), 'site', 'sites') . ' refused automated visits: ' . self::hosts(implode(',', $refused), count($refused));
                    }
                    $emptyTotal = $total - count($refused);
                    if ($emptyTotal > 0) {
                        $parts[] = self::count($emptyTotal, 'site', 'sites') . ' gave nothing usable: ' . self::hosts(implode(',', $empty), $emptyTotal);
                    }
                } elseif (preg_match('/(\d+) had candidates but 0 rows:\s*(.*)$/', trim($part), $p)) {
                    $parts[] = self::count((int) $p[1], 'site', 'sites') . ' listed entries but none matched: ' . self::hosts($p[2], (int) $p[1]);
                }
            }
            return $parts !== [] ? implode('. ', $parts) : null;
        }
        return 'Worked on the search';   // a kind this list does not know yet: said safely
    }

    /** An error event in plain words: what could not be read, and that the search went on. */
    public static function error(string $msg): string
    {
        if (preg_match('/^search failed for (.+?): /s', $msg, $m)) {
            return 'A web search could not run: "' . self::cut(self::clean($m[1]), self::QUERY_MAX) . '". The search went on without it.';
        }
        if (preg_match('/\bfailed for ([A-Za-z0-9.-]+\.[A-Za-z]{2,})/', $msg, $m)) {
            return 'Could not read ' . self::host($m[1]) . '. The search went on without it.';
        }
        return SearchCopy::eventError($msg);
    }

    /**
     * A notice (written for people by the engine) made safe to show: URLs to host names, no JSON,
     * no patterns or settings, column keys as words. Null for bookkeeping a person has no use for.
     */
    public static function notice(string $msg): ?string
    {
        $msg = trim($msg);
        if (preg_match('/^page repeated on \S+, stopped$/', $msg)) { return null; }          // the walk stops on a repeat: routine
        if (\App\Lib\Harvester\Campaign\RowFates::parse($msg) !== null) { return null; }      // what became of a page's rows past the gate: the Log's
        if (str_starts_with($msg, "This run's LLM recording")) { return null; }               // our offline replays
        if (preg_match("/^site search \\S+: (missing required search param|the site's search takes no)/", $msg)) { return null; }
        if (preg_match('/^rate limited: the search (.+) is tried again after the wait$/s', $msg, $m)) {
            return 'Paused for a moment: the search "' . self::cut(self::clean($m[1]), self::QUERY_MAX) . '" runs again after the wait';
        }
        if (preg_match('/^(\S+?): (markdown blocked|markdown did not render), stepped up to a higher proxy tier/', $msg, $m)) {
            return self::host($m[1]) . ' refused the first read, so it was read again a way that costs more';
        }
        if (preg_match("/^Reading (\\S+?) from the page HTML: its text view hides (the links to its entries' own pages|contact details)\\.?$/", $msg, $m)) {
            return self::host($m[1]) . ': reading its full pages to find ' . (str_starts_with($m[2], 'the links') ? "each entry's own page" : 'contact details');
        }
        if (preg_match("/^Reading (\\S+?)'s detail pages from the page HTML: their text view hides (.+?)\\.?$/", $msg, $m)) {
            return self::host($m[1]) . ': reading its entry pages in full to find ' . self::words($m[2]);
        }
        if (preg_match('/^(\\d+) of \\d+ rows left out: a required column is empty \\((.+)\\)$/', $msg, $m)) {
            $cols = array_values(array_filter(array_map(static fn(string $c): string => self::words(trim((string) preg_replace('/\\s+\\d+$/', '', trim($c)))), explode(',', $m[2]))));
            $last = array_pop($cols);
            return self::count((int) $m[1], 'row', 'rows') . ' left out: no ' . ($cols !== [] ? implode(', ', $cols) . ' or ' : '') . $last;
        }
        if (preg_match('/^(\\d+) of \\d+ entries of this page not stored: [^;]*((?:;.*)?)$/', $msg, $m)) {
            $more = [];
            if (preg_match('/(\\d+) held as leads/', $m[2], $x)) { $more[] = $x[1] . ' kept as leads to confirm'; }
            if (preg_match('/(\\d+) outside the requested range/', $m[2], $x)) { $more[] = $x[1] . ' outside the requested range'; }
            return self::count((int) $m[1], 'entry', 'entries') . ' of this page were not kept: the run already holds its share of unconfirmed rows'
                . ($more !== [] ? ' (' . implode(', ', $more) . ')' : '');
        }
        if (preg_match("/^(\\S+) lists (.+) only on its detail pages: reading them$/", $msg, $m)) {
            return self::host($m[1]) . ' shows ' . self::words($m[2]) . ' only on each entry\'s own page: reading those pages';
        }
        if (preg_match("/^(\\S+?)'s detail pages seldom or never give (.+): no longer read for (?:it|them)$/", $msg, $m)) {
            return self::host($m[1]) . "'s entry pages rarely give " . self::words($m[2]) . ', so they are no longer read for that';
        }
        return self::sentence(SearchCopy::notice($msg));
    }

    /** Cleans a sentence for the screen: URLs to hosts, JSON and settings out, keys as words. */
    public static function sentence(string $s): string
    {
        $s = self::clean($s);
        $s = (string) preg_replace('/\s*\((?:regex|proxy_type)[^)]*\)/i', '', $s);
        $s = self::words($s);
        $s = (string) preg_replace('/\bwww\.(?=[a-z0-9-]+\.)/i', '', $s);
        $s = trim((string) preg_replace('/\s+/', ' ', $s), " .;:");
        if ($s === '') { return 'The search noted something about a page'; }
        return mb_strtoupper(mb_substr($s, 0, 1)) . mb_substr(self::cut($s, 220), 1);
    }

    /** URLs become their host, JSON bodies and HTTP details go. */
    private static function clean(string $s): string
    {
        $s = (string) preg_replace_callback('#https?://[^\s,;)"\']+#i', static fn(array $m): string => self::host($m[0]), $s);
        $s = (string) preg_replace('/\{.*\}/s', '', $s);
        $s = (string) preg_replace('/\bUjeebu \/\w+ returned HTTP \d+:?/i', '', $s);
        return trim($s);
    }

    /** A host name for a URL or a host ("www." dropped). */
    private static function host(string $urlOrHost): string
    {
        $h = str_contains($urlOrHost, '://') ? (string) (parse_url($urlOrHost, PHP_URL_HOST) ?: '') : $urlOrHost;
        $h = strtolower(rtrim($h, '.,;:'));
        $h = (string) preg_replace('/^www\./', '', $h);
        return $h !== '' ? $h : 'a site';
    }

    /** "a.example, b.example, c.example and 5 more" (at most three named). */
    private static function hosts(string $list, int $total): string
    {
        $names = array_values(array_filter(array_map(static fn(string $h): string => self::host(trim($h)), explode(',', $list)), static fn($h) => $h !== 'a site'));
        $shown = array_slice($names, 0, 3);
        $more = max(0, $total - count($shown));
        return implode(', ', $shown) . ($more > 0 ? ' and ' . $more . ' more' : '');
    }

    /** Column keys (snake_case) as words: "ticket_price, website" reads "ticket price, website". */
    private static function words(string $s): string
    {
        return (string) preg_replace_callback('/\b[a-z0-9]+(?:_[a-z0-9]+)+\b/', static fn(array $m): string => str_replace('_', ' ', $m[0]), $s);
    }

    /** "Checked 8 rows: all kept", "Checked 8 rows: 6 kept", "Checked 3 rows: none matched". */
    private static function checkedLine(int $all, int $kept): string
    {
        return 'Checked ' . self::count($all, 'row', 'rows') . ': ' . ($kept === $all ? 'all kept' : ($kept === 0 ? 'none matched' : $kept . ' kept'));
    }

    private static function filled(int $n): string
    {
        return $n > 0 ? self::count($n, 'value', 'values') . ' filled' : 'no new values';
    }

    private static function count(int $n, string $one, string $many): string
    {
        return number_format($n) . ' ' . ($n === 1 ? $one : $many);
    }

    private static function cut(string $s, int $max): string
    {
        $s = trim((string) preg_replace('/\s+/', ' ', $s));
        if (mb_strlen($s) <= $max) { return $s; }
        $cut = mb_substr($s, 0, $max);
        $sp = mb_strrpos($cut, ' ');
        return rtrim($sp !== false && $sp > $max / 2 ? mb_substr($cut, 0, $sp) : $cut, " ,;:-/") . '…';
    }
}

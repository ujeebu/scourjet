<?php
namespace App\Lib\Harvester\Service;

/**
 * The composer's messages that use AI (spec 3.6 and decision 12, P2), kept as events of two logs in the run events
 * store: the search's own ("assist-{dataset}": the words, what happened, what its AI cost, how long it took), which the
 * Log shows among the runs' lines as "You", and the server's ("assist_all": the account, the cost and the time only,
 * no words), from which the composer's hint takes the typical cost of a message and the latency is measured.
 */
final class AssistLog
{
    public const PREFIX = 'assist-';
    /** The server's log: no person's words, only the account, the cost and the time of each message. */
    public const ALL = 'assist_all';
    /** The days the typical cost looks back over. */
    public const DAYS = 30;

    /**
     * The mark of a message whose `usd` is dollars. The lines kept before it (release 53 to 55) hold the AI's ledger credits
     * by mistake, dollars x 1000 (the measure added the ledger's credits as if they were dollars): read as dollars by usdOf.
     * What was debited was never this figure (AiActions debits the AI's own dollars); only what was shown.
     */
    public const UNIT = 'usd';

    /** A message's AI cost in dollars, from its log line's metrics (a line kept before UNIT: its figure / 1000). @param array<string, mixed> $m */
    public static function usdOf(array $m): float
    {
        $usd = (float) ($m['usd'] ?? 0);
        return ($m['unit'] ?? '') === self::UNIT ? $usd : $usd / 1000.0;
    }

    /** What a message's AI cost, as the feed and the Log say it: as said when it was kept, or said again for a line kept before UNIT. @param array<string, mixed> $m */
    public static function costOf(array $m): string
    {
        if (!array_key_exists('ai', $m)) { return ''; }   // not a message's line
        return ($m['unit'] ?? '') === self::UNIT ? (string) $m['ai'] : self::said(self::usdOf($m));
    }

    public static function runId(string $datasetId): string
    {
        return self::PREFIX . $datasetId;
    }

    public static function isAssist(string $runId): bool
    {
        return str_starts_with($runId, self::PREFIX);
    }

    /**
     * A line's metrics on the search's log: the words, the typed reply, what its AI cost and how long it took, and the proposal it
     * answers ($answers: its Apply's, Skip's or Read it again's, so the feed shows that card closed). @param array<string, mixed> $reply
     * @return array<string, mixed>
     */
    public static function metrics(string $words, array $reply, float $usd, int $ms, ?string $answers = null): array
    {
        return ['usd' => round($usd, 6), 'unit' => self::UNIT, 'ai' => self::said($usd), 'ms' => $ms, 'words' => mb_substr($words, 0, 2000), 'reply' => $reply]
            + ($answers !== null ? ['answers' => mb_substr($answers, 0, 64)] : []);
    }

    /**
     * A deleted note's line on the search's log: what the deletion said ($reply, costing nothing) and the note as it was
     * (`deletes`: its id, words, when it was saved and the run that used it), so the feed keeps the words marked deleted.
     * @param array<string, mixed> $note @param array<string, mixed> $reply @return array<string, mixed>
     */
    public static function deletedMetrics(array $note, array $reply): array
    {
        return self::metrics('', $reply, 0.0, 0) + ['deletes' => ['id' => mb_substr((string) ($note['id'] ?? ''), 0, 64), 'text' => mb_substr((string) ($note['text'] ?? ''), 0, 2000),
            'at' => (string) ($note['at'] ?? ''), 'run' => isset($note['run']) && is_numeric($note['run']) ? (int) $note['run'] : null]];
    }

    /** The note a log line says was deleted (deletedMetrics), or null. @param array<string, mixed> $m a line's metrics @return ?array{id: string, text: string, at: string, run: ?int} */
    public static function deleted(array $m): ?array
    {
        $n = $m['deletes'] ?? null;
        return is_array($n) && is_string($n['id'] ?? null) && $n['id'] !== '' ? ['id' => $n['id'], 'text' => (string) ($n['text'] ?? ''), 'at' => (string) ($n['at'] ?? ''),
            'run' => isset($n['run']) && is_numeric($n['run']) ? (int) $n['run'] : null] : null;
    }

    /**
     * $reply kept as what became of proposal $proposalId when no message of the person's made it (a change's re-plan that failed,
     * ReplanSnapshot::restore): on the search's log only, costing nothing, so the feed shows the card closed with it (the newest
     * answer is the one it shows). Never on the server's log: no message was sent. @param array<string, mixed> $reply
     */
    public static function keepAnswer(\App\Lib\Harvester\Repository\RunEventRepository $events, string $datasetId, string $proposalId, array $reply): void
    {
        $id = self::runId($datasetId);
        $events->append(new \App\Lib\Harvester\Domain\RunEvent(bin2hex(random_bytes(8)), $id, $events->nextSeq($id), gmdate('Y-m-d\TH:i:s\Z', \App\Lib\Clock::now()),
            \App\Lib\Harvester\Domain\RunStage::Learn, 'you', self::line('', self::saidOf($reply)), 0.0, self::metrics('', $reply, 0.0, 0, $proposalId)));
    }

    /**
     * The line the Log shows for a message: the words as sent (quoted), then what happened.
     */
    public static function line(string $words, string $said): string
    {
        $w = mb_substr(trim((string) preg_replace('/\s+/u', ' ', $words)), 0, 300);
        return '“' . $w . (mb_strlen(trim($words)) > 300 ? '…' : '') . '” ' . trim($said);
    }

    /**
     * The typical AI cost of one message for $workspaceId, in dollars: the median of its own messages of the last DAYS days
     * that used AI, else the median of every account's, measured the same way; null when there is none yet.
     *
     * @param list<array> $all the server's log (RunEvent::toArray())
     */
    public static function typicalUsd(array $all, string $workspaceId, int $now): ?float
    {
        $from = $now - self::DAYS * 86400;
        $mine = [];
        $every = [];
        foreach ($all as $e) {
            $m = (array) ($e['metrics'] ?? []);
            $usd = self::usdOf($m);
            $at = strtotime((string) ($e['ts'] ?? ''), $now);
            if ($usd <= 0 || $at === false || $at < $from) { continue; }
            $every[] = $usd;
            if ((string) ($m['ws'] ?? '') === $workspaceId) { $mine[] = $usd; }
        }
        $median = static function (array $v): ?float {
            if ($v === []) { return null; }
            sort($v);
            $n = count($v);
            return $n % 2 === 1 ? $v[intdiv($n, 2)] : ($v[$n / 2 - 1] + $v[$n / 2]) / 2;
        };
        return $median($mine) ?? $median($every);
    }

    /** How many messages $workspaceId has sent (the hint leaves after the tenth). @param list<array> $all */
    public static function sentBy(array $all, string $workspaceId): int
    {
        $n = 0;
        foreach ($all as $e) { if ((string) (($e['metrics'] ?? [])['ws'] ?? '') === $workspaceId) { $n++; } }
        return $n;
    }

    /**
     * The answer time's percentiles, in milliseconds, over the server's messages (spec 7.3: p95 measured).
     * @param list<array> $all @return array{n: int, p50: int, p95: int, max: int}
     */
    public static function latency(array $all): array
    {
        $ms = [];
        foreach ($all as $e) { $v = (int) ((($e['metrics'] ?? [])['ms']) ?? 0); if ($v > 0) { $ms[] = $v; } }
        if ($ms === []) { return ['n' => 0, 'p50' => 0, 'p95' => 0, 'max' => 0]; }
        sort($ms);
        $at = static fn(float $p): int => $ms[max(0, (int) ceil($p * count($ms)) - 1)];
        return ['n' => count($ms), 'p50' => $at(0.5), 'p95' => $at(0.95), 'max' => end($ms)];
    }

    /**
     * The exchange that asked proposal $proposalId, newest first (its words and its reply as kept, with what its AI cost), or
     * null when no message of the search did. @param list<array> $events the search's log (RunService::assistEvents)
     * @return ?array{words: string, reply: array<string, mixed>}
     */
    public static function asked(array $events, string $proposalId): ?array
    {
        foreach (array_reverse($events) as $e) {
            $m = (array) ($e['metrics'] ?? []);
            $r = AssistReply::clean($m['reply'] ?? null);
            if ($r !== null && in_array($r['kind'], ['proposal', 'ask'], true) && $r['id'] === $proposalId && !isset($m['answers'])) {
                return ['words' => (string) ($m['words'] ?? ''), 'reply' => $r + ['cost' => self::costOf($m)]];
            }
        }
        return null;
    }

    /**
     * What the answer kept for proposal $proposalId said (its Apply's, Skip's or Read it again's: the newest), or null when none was
     * kept. @param list<array> $events the search's log (RunService::assistEvents)
     */
    public static function answerTo(array $events, string $proposalId): ?string
    {
        foreach (array_reverse($events) as $e) {
            $m = (array) ($e['metrics'] ?? []);
            if (($m['answers'] ?? null) === $proposalId && ($r = AssistReply::clean($m['reply'] ?? null)) !== null) { return self::saidOf($r); }
        }
        return null;
    }

    /**
     * A message's AI in dollars: the search's LLM lines of an action or a content check since $since (an LLM line's credits are
     * dollars x 1000: BudgetLedger, $1 = 1000). @param iterable<\App\Lib\Harvester\Domain\CostEntry> $entries
     */
    public static function aiUsdSince(iterable $entries, string $since): float
    {
        $usd = 0.0;
        foreach ($entries as $e) {
            if ($e->provider === 'LLM' && $e->ts >= $since && (BudgetLedger::isActionOp($e->op) || $e->op === BudgetLedger::POLICY_OP)) {
                $usd += (float) $e->credits / 1000.0;
            }
        }
        return $usd;
    }

    /** The words a typed reply says first (AssistReply): an answer's text, a note's, a command's result, a refusal's message. */
    public static function saidOf(array $reply): string
    {
        // An ask (SteerAsk) says its questions.
        $asks = is_array($reply['questions'] ?? null) ? implode(' ', array_map(static fn($q): string => is_array($q) ? (string) ($q['text'] ?? '') : '', $reply['questions'])) : '';
        return trim((string) ($reply['text'] ?? $reply['result'] ?? $reply['message'] ?? $reply['summary'] ?? $reply['question'] ?? $asks));
    }

    /**
     * What a message's AI cost, as the account sees it: credits hosted (at its balance's price), dollars self-hosted in the
     * one money formatter ("$0.05", "under $0.01"). '' for none, or hosted with no price.
     */
    public static function said(float $usd): string
    {
        if ($usd <= 0) { return ''; }
        if (\App\Lib\Account\Edition::isHosted()) {
            $c = \App\Lib\Account\CostDisplay::aiCreditsAtBalance($usd);
            return $c === null ? '' : \App\Lib\Account\CostDisplay::credits(max(1, $c));
        }
        return \App\Lib\Account\Dollars::amount($usd);
    }

    /** The same as an estimate: "about 83 credits", "about $0.05", "under $0.01" (never "about under"); '' as said() is. */
    public static function saidAbout(float $usd): string
    {
        if ($usd <= 0) { return ''; }
        if (\App\Lib\Account\Edition::isHosted()) { return ($said = self::said($usd)) === '' ? '' : 'about ' . $said; }
        return \App\Lib\Account\Dollars::about($usd);
    }
}

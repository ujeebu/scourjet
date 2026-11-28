<?php
namespace App\Lib\Harvester\Policy;

use App\Lib\Clock;
use App\Lib\Harvester\Service\LogRedactor;

/**
 * The content check's log for abuse review (spec 4.7): <dir>/decisions-YYYY-MM.jsonl, append only,
 * mode 600, one line per check: {ts, request_id, surface (ui, api...), where (create, steer...), account,
 * workspace, dataset, key_id, decision, category, severity, confidence, rule_hits, policy_version,
 * language, usd, cached, digest}, and "text" (capped at 2,000 characters, secrets redacted) only for a
 * refusal or a review: an allowed check keeps its digest alone. A failed check is a line of its own
 * (decision "unavailable", with why). Refusals' AI also goes to <dir>/ops-ledger.jsonl, the ops ledger:
 * spent by ScourJet, never billed (decision 5). Neither is ever shown in the product.
 */
final class DecisionLog
{
    /** The longest text a line keeps, in characters. */
    public const TEXT_MAX = 2000;

    public function __construct(private readonly string $dir) {}

    /** @param array<string, mixed> $line */
    public function append(array $line): void
    {
        $this->write('decisions-' . gmdate('Y-m', Clock::now()) . '.jsonl', ['ts' => gmdate('Y-m-d\TH:i:s\Z', Clock::now())] + $line);
    }

    /** A refusal's AI cost, ScourJet's own (never billed); self-hosted, the install's, counted in its monthly AI budget (spentThisMonth). */
    public function opsSpend(string $requestId, string $workspace, string $account, string $where, float $usd, string $dataset = ''): void
    {
        if ($usd <= 0.0) { return; }
        $this->write('ops-ledger.jsonl', ['ts' => gmdate('Y-m-d\TH:i:s\Z', Clock::now()), 'request_id' => $requestId, 'workspace' => $workspace,
            'account' => $account, 'op' => 'llm:policy', 'where' => $where, 'usd' => round($usd, 8), 'billed' => false]
            + ($dataset !== '' ? ['dataset' => $dataset] : []));
    }

    /**
     * The refused checks' AI this calendar month (UTC) for $workspace, and, given $dataset, for that search alone: the ops
     * ledger's lines. Self-hosted, they are the install's own AI spend, so its monthly budgets count them (LlmBudget).
     */
    public function spentThisMonth(string $workspace, ?string $dataset = null): float
    {
        $f = $this->dir . '/ops-ledger.jsonl';
        if (!is_file($f)) { return 0.0; }
        $month = gmdate('Y-m', Clock::now());
        $sum = 0.0;
        foreach (new \SplFileObject($f) as $raw) {
            if (!is_string($raw) || $raw === '' || !str_contains($raw, $month)) { continue; }
            $l = json_decode($raw, true);
            if (!is_array($l) || !str_starts_with((string) ($l['ts'] ?? ''), $month) || ($l['workspace'] ?? null) !== $workspace) { continue; }
            if ($dataset !== null && ($l['dataset'] ?? null) !== $dataset) { continue; }
            $sum += (float) ($l['usd'] ?? 0.0);
        }
        return $sum;
    }

    /** The text a refuse or review line keeps: secrets redacted, capped. */
    public static function keptText(string $text): string
    {
        $redacted = (new LogRedactor(false, '', LogRedactor::environmentSecrets()))->line($text);
        return mb_substr($redacted, 0, self::TEXT_MAX);
    }

    /** @param array<string, mixed> $line */
    private function write(string $name, array $line): void
    {
        if (!is_dir($this->dir) && !@mkdir($this->dir, 0700, true) && !is_dir($this->dir)) {
            error_log('SJ policy: the decision log directory could not be made: ' . $this->dir);
            return;
        }
        $f = $this->dir . '/' . $name;
        $new = !is_file($f);
        $old = umask(0077);
        try {
            $ok = @file_put_contents($f, json_encode($line, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE) . "\n", FILE_APPEND | LOCK_EX);
        } finally {
            umask($old);
        }
        if ($ok === false) { error_log('SJ policy: a decision log line was not written to ' . $f); return; }
        if ($new) { @chmod($f, 0600); }
    }
}

<?php
namespace App\Lib\Harvester\Policy;

use App\Lib\Clock;

/**
 * Requests for a person to look again at a refusal (spec 4.6, "Ask for a review"): the check's id and
 * an optional note of up to 500 characters, kept in <dir>/reviews.jsonl (append only, mode 600) beside
 * the decision log, with the account and workspace that asked. Only a check this workspace was refused
 * can be named. The operator's tool that lists and answers them comes with the holds (phase P0b);
 * until then each request is also one line of the error log ("SJ policy review requested").
 */
final class PolicyReviews
{
    public const NOTE_MAX = 500;

    public function __construct(private readonly string $dir) {}

    /** The decision log's line of refused check $checkId of $workspace, or null when there is none. @return array<string, mixed>|null */
    public function refusal(string $checkId, string $workspace): ?array
    {
        if (preg_match('/^pol_[0-9a-f]{16}$/', $checkId) !== 1 || $workspace === '') { return null; }
        $files = glob($this->dir . '/decisions-*.jsonl') ?: [];
        rsort($files);
        foreach (array_slice($files, 0, 13) as $f) {
            $h = @fopen($f, 'r');
            if ($h === false) { continue; }
            try {
                while (($line = fgets($h)) !== false) {
                    if (!str_contains($line, $checkId)) { continue; }
                    $a = json_decode($line, true);
                    if (is_array($a) && ($a['request_id'] ?? '') === $checkId && ($a['workspace'] ?? '') === $workspace && ($a['decision'] ?? '') === Verdict::REFUSE) {
                        return $a;
                    }
                }
            } finally {
                fclose($h);
            }
        }
        return null;
    }

    /** True when a review of $checkId was asked already. */
    public function asked(string $checkId): bool
    {
        $f = $this->dir . '/reviews.jsonl';
        return is_file($f) && str_contains((string) @file_get_contents($f), '"request_id":"' . $checkId . '"');
    }

    /** Keeps the request (once per check). False when $checkId is not a refusal of $workspace. */
    public function ask(string $checkId, string $workspace, string $account, string $note): bool
    {
        if ($this->refusal($checkId, $workspace) === null) { return false; }
        if ($this->asked($checkId)) { return true; }
        if (!is_dir($this->dir) && !@mkdir($this->dir, 0700, true) && !is_dir($this->dir)) { return false; }
        $f = $this->dir . '/reviews.jsonl';
        $new = !is_file($f);
        $line = ['ts' => gmdate('Y-m-d\TH:i:s\Z', Clock::now()), 'request_id' => $checkId, 'workspace' => $workspace, 'account' => $account,
            'note' => DecisionLog::keptText(mb_substr(trim($note), 0, self::NOTE_MAX)), 'state' => 'open'];
        $old = umask(0077);
        try {
            $ok = @file_put_contents($f, json_encode($line, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n", FILE_APPEND | LOCK_EX) !== false;
        } finally {
            umask($old);
        }
        if ($ok && $new) { @chmod($f, 0600); }
        if ($ok) { error_log('SJ policy review requested: ' . $checkId . ' (workspace ' . $workspace . ')'); }
        return $ok;
    }
}

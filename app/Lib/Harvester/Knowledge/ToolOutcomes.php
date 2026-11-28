<?php
namespace App\Lib\Harvester\Knowledge;

use App\Lib\Harvester\Campaign\ToolLedger;
use App\Lib\Harvester\Domain\{Dataset, DatasetRow};

/**
 * The tool knowledge base's learned layer: what each tool gave the searches of a kind of row,
 * from every pass's own accounting (Campaign\ToolLedger: calls, pages, entities, credits, AI
 * dollars, seconds by tool) and its own rows at the pass end (rows each tool found first, kept and
 * cut, by host). Kept in the server's rules store (RulesStore::noteToolOutcomes, `tools`), counts
 * only, beside the search types' outcomes and the productive sources it extends; read offline by
 * bin/tool-knowledge.php, and by the tool policy (Discovery\ToolPolicy) to score the tools of a
 * search. It never leaves the server: the catalog (ToolCatalog) is the shareable part.
 */
final class ToolOutcomes
{
    /**
     * One pass's outcome by tool: the ledger's totals with the rows the pass found first (this
     * cycle's rows, cut ones included) told to their tool by the page or search they came from.
     * Rows no step of the pass saw (an earlier pass's) count nowhere.
     *
     * @param array<string,mixed> $ledger ToolLedger::summary()
     * @param iterable<DatasetRow> $rows the dataset's rows, cut ones included
     * @return array<string, array<string, mixed>> tool => {calls, pages, rows, kept, cut, entities, credits, ai_usd, seconds, hosts}
     */
    public static function ofPass(array $ledger, iterable $rows, int $cycle): array
    {
        $out = [];
        foreach ((array) ($ledger['tools'] ?? []) as $tool => $t) {
            $out[(string) $tool] = ['calls' => (int) ($t['calls'] ?? 0), 'pages' => (int) ($t['pages'] ?? 0), 'rows' => 0, 'kept' => 0, 'cut' => 0,
                'entities' => (int) ($t['entities'] ?? 0) + (int) ($t['merged'] ?? 0), 'credits' => (float) ($t['credits'] ?? 0), 'ai_usd' => (float) ($t['ai_usd'] ?? 0),
                'seconds' => (float) ($t['seconds'] ?? 0), 'hosts' => []];
        }
        foreach ($rows as $row) {
            if (!$row instanceof DatasetRow || $row->cycle !== $cycle) { continue; }
            $tool = ToolLedger::rowTool($ledger, (array) $row->source);
            if ($tool === null) { continue; }
            $out[$tool] ??= ['calls' => 0, 'pages' => 0, 'rows' => 0, 'kept' => 0, 'cut' => 0, 'entities' => 0, 'credits' => 0.0, 'ai_usd' => 0.0, 'seconds' => 0.0, 'hosts' => []];
            $cut = $row->reviewState === 'cut';
            $out[$tool]['rows']++;
            $out[$tool][$cut ? 'cut' : 'kept']++;
            $host = RulesStore::bare((string) (parse_url((string) ($row->source['url'] ?? ''), PHP_URL_HOST) ?: ''));
            if ($host !== '') {
                $out[$tool]['hosts'][$host]['rows'] = ($out[$tool]['hosts'][$host]['rows'] ?? 0) + 1;
                $out[$tool]['hosts'][$host]['kept'] = ($out[$tool]['hosts'][$host]['kept'] ?? 0) + ($cut ? 0 : 1);
                $out[$tool]['hosts'][$host]['cut'] = ($out[$tool]['hosts'][$host]['cut'] ?? 0) + ($cut ? 1 : 0);
            }
        }
        return $out;
    }

    /** A pass's outcome noted in the rules store, under the pass's kind of row. @param array<string,mixed> $ledger @param iterable<DatasetRow> $rows */
    public static function note(RulesStore $rules, array $ledger, iterable $rows, int $cycle): array
    {
        $byTool = self::ofPass($ledger, $rows, $cycle);
        $rules->noteToolOutcomes((string) ($ledger['kind'] ?? ''), $byTool);
        return $byTool;
    }

    /**
     * A tool's learned figures for a kind of row (its counts and what they come to). Its right rows
     * are what it kept less those found wrong since (`wrong`: the user's cuts and wrong-cell marks, an
     * offline check's: ToolMarks), the raw counts kept beside them: the share of its rows right
     * (precision; null under $minRows rows), right rows per 100 credits and per minute (`correct_per_*`;
     * `kept_per_*` the raw kept), and credits and seconds a call. With no data for the kind, the tool's
     * counts over every kind give its credits and seconds a call, never its rows (another kind of row
     * says nothing of them).
     *
     * @param array<string, array<string, array<string, mixed>>> $outcomes RulesStore::toolOutcomes()
     * @return array{calls: float, rows: float, kept: float, wrong: float, correct: float, cut: float, credits: float, seconds: float, ai_usd: float, passes: int,
     *   precision: ?float, kept_per_100_credits: ?float, correct_per_100_credits: ?float, kept_per_minute: ?float, correct_per_minute: ?float,
     *   credits_per_call: ?float, seconds_per_call: ?float, kind_data: bool}
     */
    public static function stats(array $outcomes, string $tool, ?string $kind, int $minRows = 10): array
    {
        $byKind = (array) ($outcomes[$tool] ?? []);
        $f = (array) ($byKind[$kind ?? '_any'] ?? []);
        $all = ['calls' => 0.0, 'credits' => 0.0, 'seconds' => 0.0];
        foreach ($byKind as $c) {
            foreach ($all as $k => $_) { $all[$k] += (float) ($c[$k] ?? 0); }
        }
        $n = static fn(string $k): float => (float) ($f[$k] ?? 0);
        $calls = $n('calls');
        $rows = $n('rows');
        $kept = $n('kept');
        $wrong = min($kept, $n('wrong'));
        $correct = $kept - $wrong;
        $credits = $n('credits');
        $seconds = $n('seconds');
        return [
            'calls' => $calls, 'rows' => $rows, 'kept' => $kept, 'wrong' => $wrong, 'correct' => $correct, 'cut' => $n('cut'), 'credits' => $credits, 'seconds' => $seconds, 'ai_usd' => $n('ai_usd'),
            'passes' => (int) ($f['passes'] ?? 0),
            'precision' => $rows >= max(1, $minRows) ? round($correct / $rows, 4) : null,
            'kept_per_100_credits' => $credits > 0 && $calls > 0 ? round($kept / $credits * 100, 4) : null,
            'correct_per_100_credits' => $credits > 0 && $calls > 0 ? round($correct / $credits * 100, 4) : null,
            'kept_per_minute' => $seconds > 0 && $calls > 0 ? round($kept / $seconds * 60, 4) : null,
            'correct_per_minute' => $seconds > 0 && $calls > 0 ? round($correct / $seconds * 60, 4) : null,
            'credits_per_call' => $all['calls'] > 0 ? round($all['credits'] / $all['calls'], 4) : null,
            'seconds_per_call' => $all['calls'] > 0 ? round($all['seconds'] / $all['calls'], 4) : null,
            'kind_data' => $calls > 0,
        ];
    }
}

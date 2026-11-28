<?php

declare(strict_types=1);

namespace App\Lib\Engine\Run;

use App\Lib\Engine\Log\PassRecorder;
use App\Lib\Engine\Thresholds;
use App\Lib\Harvester\Domain\DatasetRow;
use App\Lib\Harvester\Frontier\Cursor;
use App\Lib\Harvester\Judge\KindCheck;

/**
 * Judged samples per source (spec 6.7, source-selection 6.6: precision comes only from judged samples and marks): the first
 * samples.rows rows each source keeps (a host's pages, a site's own search, a search whose results are rows) are checked
 * at once, before more is spent on it, against what the request asks of a row: its own checks first, in code and for free
 * (SampleChecks: a value outside a range it names, a condition it requires answered against, a place outside its location),
 * then the row-kind check (Judge\KindCheck, on the cheapest model) on the rows the code passed. A source whose sample shows
 * samples.fail_at rows or more that fail is left, whatever they fail (the person's named sources are read last instead);
 * one with fewer is read after the others by the share of its sample that was right (ActionModel::weigh). Its AI is the
 * pass's (the client is metered on the pass's meter: counted in its spend and stopped at its cap), said in the Log and kept
 * apart in the run's spend (its own line: llm:sample).
 *
 * The sample comes early: until a source's sample is judged, a step of it reads samples.pages_before listing pages and the
 * detail pages of samples.rows rows at most (beforeJudged), and the rows whose requested values are known are the ones
 * sampled first, so a source is judged on what it gives before more is spent on it.
 *
 * The parked source_samples. One check per step at most, for every source whose sample is due; at most
 * samples.max_sources sources a pass.
 */
final class SourceSamples
{
    /** The parked switch (app/Config/parked.json). */
    public const SWITCH = 'source_samples';

    /** The purpose its calls are recorded under. */
    public const PURPOSE = 'source_sample';

    /** The cost line the samples' AI is kept on (BudgetLedger::recordLlmSpend). */
    public const OP = 'llm:sample';

    /** The verdict classes that are not the search's kind (KindCheck::check). */
    private const WRONG = ['other', 'subject', 'unmet'];

    /** The families a sample is taken of: the sources whose rows are their own. */
    private const SAMPLED = [Family::PAGE, Family::SITE, Family::ROWS_SEARCH, Family::ANSWER, Family::CRAWL];

    /** What a failed row was failed on: the kind check's verdict beside the request's own checks (SampleChecks). */
    private const KIND = 'kind';

    /** @var array<string, array<string, DatasetRow>> family key => row id => the row, the sample so far */
    private array $sample = [];
    /** @var array<string, string> family key => its label */
    private array $labels = [];
    /** @var array<string, array<string, mixed>> family key => what its check found */
    private array $judged = [];
    private float $usd = 0.0;
    private int $checks = 0;
    /** @var list<string> what the Log is told, drained by the loop */
    private array $notices = [];
    /** @var ?array<string, mixed> what one row of the search is (KindCheck::resolved), read once */
    private ?array $kind = null;
    private ?SampleChecks $rules = null;

    /**
     * @param array<string, mixed> $sources the search's sources (KindCheck::resolved: what one row is; its constraints and location)
     * @param \Closure(): float $aiUsd the pass's AI dollars so far (what a check cost is measured around it)
     * @param array<int, mixed> $schema the search's columns (what the request's own checks read: SampleChecks; none, none checked)
     */
    public function __construct(
        private readonly KindCheck $check,
        private readonly array $sources,
        private readonly string $objective,
        private readonly \Closure $aiUsd,
        private readonly ?PassRecorder $log = null,
        private readonly ?bool $hosted = null,
        private readonly array $schema = [],
        /** The pass's account rate (read once a pass): a check's cost said in credits at it, hosted; null or unread: dollars of AI. */
        private readonly ?\App\Lib\Harvester\Money\AccountRate $rate = null,
    ) {}

    public static function on(): bool
    {
        return \App\Lib\Harvester\Parked::on(self::SWITCH);
    }

    /**
     * What a step of $c's source may read before its sample is judged: [listing pages, detail pages], or null when it is read
     * as before (its sample was judged, it is no source a sample is taken of, the pass checked samples.max_sources sources,
     * or the search says nothing a row can be checked against).
     *
     * @return ?array{0: int, 1: int}
     */
    public function beforeJudged(Cursor $c): ?array
    {
        if (!$this->judgeable()) { return null; }
        $fam = Family::of($c);
        if (!in_array($fam->type, self::SAMPLED, true) || isset($this->judged[$fam->key]) || count($this->judged) >= (int) Thresholds::get('samples.max_sources')) {
            return null;
        }
        return [max(1, (int) Thresholds::get('samples.pages_before')), max(1, (int) Thresholds::get('samples.rows'))];
    }

    /**
     * After a step of $c that saved $rows: its source's sample grows (the rows whose requested values are known first); once
     * a source's sample is full, it is checked now (with every other one due), and the model is told (left, or weighed).
     *
     * @param list<DatasetRow> $rows the rows the step saved
     */
    public function afterStep(Cursor $c, array $rows, ActionModel $m): void
    {
        // A search that says neither what one row is nor anything its rows can be checked against has nothing to check its sources by.
        if (!$this->judgeable()) { return; }
        $fam = Family::of($c);
        if (!in_array($fam->type, self::SAMPLED, true) || isset($this->judged[$fam->key])) { return; }
        $want = max(1, (int) Thresholds::get('samples.rows'));
        $host = str_contains($fam->key, ':') && in_array($fam->type, [Family::PAGE, Family::SITE], true) ? substr($fam->key, strpos($fam->key, ':') + 1) : null;
        $own = [];
        foreach ($rows as $r) {
            // A host's own rows: a row it merged into that came from elsewhere is not its sample.
            if ($host !== null && Family::bare((string) parse_url((string) ($r->source['url'] ?? ''), PHP_URL_HOST)) !== $host) { continue; }
            $own[] = $r;
        }
        // The rows the request's checks can judge first: those whose requested values its pages gave (a stable order otherwise).
        usort($own, fn(DatasetRow $a, DatasetRow $b): int => ($this->rules()->settled($a) ? 0 : 1) <=> ($this->rules()->settled($b) ? 0 : 1));
        foreach ($own as $r) {
            if (count($this->sample[$fam->key] ?? []) >= $want) { break; }
            $this->sample[$fam->key][$r->id] = $r;
        }
        $this->labels[$fam->key] = $fam->label;
        if (count($this->sample[$fam->key] ?? []) >= $want) { $this->judge($m); }
    }

    /** The sources whose sample is full and not checked yet, checked in one call (within samples.max_sources a pass). */
    private function judge(ActionModel $m): void
    {
        $want = max(1, (int) Thresholds::get('samples.rows'));
        $due = [];
        foreach ($this->sample as $key => $rows) {
            if (!isset($this->judged[$key]) && count($rows) >= $want && count($this->judged) + count($due) < (int) Thresholds::get('samples.max_sources')) { $due[$key] = $rows; }
        }
        if ($due === []) { return; }
        $all = [];
        foreach ($due as $key => $sample) {
            foreach ($sample as $id => $row) { $all[$key . '|' . $id] = $row; }
        }
        // The request's own checks, in code: a row they fail is wrong, and never sent to the AI.
        $failed = $this->rules()->failures($all);
        $kind = $this->kind();
        $ask = [];
        foreach ($all as $k => $row) {
            if (!isset($failed[$k])) { $ask[$k] = array_filter($row->fields, static fn($v): bool => is_scalar($v) && trim((string) $v) !== ''); }
        }
        $verdicts = [];
        $usd = 0.0;
        if ($kind['kind'] !== '' && $ask !== []) {
            $before = ($this->aiUsd)();
            try {
                $verdicts = $this->check->check($ask, $kind['kind'], $kind['criteria'], $this->objective, $kind['facts'], $kind['also'], $kind['relation'] ?? null);
            } catch (\Throwable $e) {
                error_log('SJ source samples: the check failed (' . $e::class . ': ' . $e->getMessage() . ')');
            }
            $usd = max(0.0, ($this->aiUsd)() - $before);
            $this->usd += $usd;
            $this->checks++;
        }
        $said = [];
        foreach ($due as $key => $sample) {
            $right = $wrong = $unsure = 0;
            /** @var array<string, list<string>> $by what each failed row was failed on => what shows it */
            $by = [];
            foreach ($sample as $id => $row) {
                if (($f = $failed[$key . '|' . $id] ?? null) !== null) {
                    $wrong++;
                    $by[$f['check']][] = $f['detail'];
                    continue;
                }
                if ($kind['kind'] === '') {
                    // No kind to check: a row the code passed is right once its requested values are known, unsure until then.
                    $this->rules()->settled($row) ? $right++ : $unsure++;
                    continue;
                }
                $v = $verdicts[$key . '|' . $id] ?? null;
                if ($v === null) { continue; }
                if (in_array($v['class'], self::WRONG, true)) {
                    $wrong++;
                    $by[self::KIND][] = trim((string) ($v['row_kind'] ?? ''));
                } elseif ($v['class'] === 'same') { $right++; } else { $unsure++; }
            }
            $answered = $right + $wrong + $unsure;
            $label = $this->labels[$key] ?? $key;
            $action = match (true) {
                $answered === 0 => 'unchecked',
                $wrong >= max(1, (int) Thresholds::get('samples.fail_at')) && !$m->named($key) => 'left',
                $wrong > 0 => 'lowered',
                default => 'kept',
            };
            if ($action === 'left') {
                $m->leaveForSample($key, $wrong . ' of the ' . $answered . ' rows checked ' . self::failedWords($by));
            } elseif ($action === 'lowered') {
                // Read after the others by the share of its sample that was right (unsure rows given the benefit of the doubt).
                $m->weigh($key, ($answered - $wrong) / $answered);
            }
            $wrongBy = array_map('count', $by);
            $this->judged[$key] = ['family' => $key, 'rows' => count($sample), 'right' => $right, 'wrong' => $wrong, 'unsure' => $unsure, 'action' => $action]
                + ($wrongBy !== [] ? ['wrong_by' => $wrongBy] : []);
            $said[] = $label . ($action === 'left' ? ' stopped (' . $wrong . ' of ' . $answered . ' ' . self::shortWords($by) . ')'
                : ($action === 'lowered' ? ' read later (' . $wrong . ' of ' . $answered . ' ' . self::shortWords($by) . ')'
                : ($action === 'unchecked' ? ' not checked' : ' kept')));
            try {
                $this->log?->sample(['family' => $key, 'family_type' => Family::typeOfKey($key), 'rows' => count($sample), 'right' => $right, 'wrong' => $wrong,
                    'unsure' => $unsure, 'decided' => $action, 'cost_usd' => round($usd / max(1, count($due)), 6)] + ($wrongBy !== [] ? ['wrong_by' => $wrongBy] : []));
            } catch (\Throwable $e) {
                $this->log?->log()->failed($e);
            }
        }
        foreach ($m->drainNotices() as $line) { $this->notices[] = $line; }
        $this->notices[] = 'Checked ' . $want . ' rows from ' . (count($due) === 1 ? 'a source' : 'each of ' . count($due) . ' sources') . ' for ' . $this->cost($usd) . ': '
            . implode('; ', $said);
    }

    /**
     * Why a source's failed rows failed, after "N of the M rows checked": one reason in full ("are outside the requested range
     * (start_date 2026-12-01)", "are another kind of thing (pharmacy)"), several each with its count.
     *
     * @param array<string, list<string>> $by
     */
    private static function failedWords(array $by): string
    {
        $parts = [];
        foreach ($by as $check => $shown) {
            $what = self::mostSaid($shown);
            $parts[$check] = match ($check) {
                SampleChecks::RANGE => 'outside the requested range' . ($what !== '' ? ' (' . $what . ')' : ''),
                SampleChecks::PLACE => 'outside ' . ($what !== '' ? $what : 'the requested place'),
                SampleChecks::CONDITIONS => 'not meeting the request' . ($what !== '' ? ' (' . $what . ')' : ''),
                default => 'another kind of thing' . ($what !== '' ? ' (' . $what . ')' : ''),
            };
        }
        if (count($parts) === 1) { return 'are ' . reset($parts); }
        $each = [];
        foreach ($parts as $check => $words) { $each[] = count($by[$check]) . ' ' . $words; }
        return 'fail the request: ' . implode(', ', $each);
    }

    /** The same, short, for the Log's line of checks ("another kind: pharmacy", "outside the requested range"). @param array<string, list<string>> $by */
    private static function shortWords(array $by): string
    {
        $parts = [];
        foreach ($by as $check => $shown) {
            $what = self::mostSaid($shown);
            $parts[] = (count($by) > 1 ? count($shown) . ' ' : '') . match ($check) {
                SampleChecks::RANGE => 'outside the requested range',
                SampleChecks::PLACE => 'outside ' . ($what !== '' ? $what : 'the requested place'),
                SampleChecks::CONDITIONS => 'not meeting the request',
                default => 'another kind' . ($what !== '' ? ': ' . $what : ''),
            };
        }
        return implode(', ', $parts);
    }

    /** The value said most often among $shown ('' for none). @param list<string> $shown */
    private static function mostSaid(array $shown): string
    {
        $counts = array_count_values(array_values(array_filter($shown, static fn(string $s): bool => $s !== '')));
        arsort($counts);
        return (string) (array_key_first($counts) ?? '');
    }

    /** True when a sample can be checked against anything: what one row is, or the request's own checks. */
    private function judgeable(): bool
    {
        return $this->kind()['kind'] !== '' || $this->rules()->active();
    }

    /** @return array{kind: string, category: string, criteria: string, facts: list<array<string, string>>, also: list<string>, relation?: array{word: string, subject: string}} what one row is, read once */
    private function kind(): array
    {
        return $this->kind ??= KindCheck::resolved($this->sources);
    }

    private function rules(): SampleChecks
    {
        return $this->rules ??= new SampleChecks($this->objective, $this->schema, $this->sources);
    }

    /**
     * What a check cost, in the edition's units: hosted, credits at the account's own rate (CreditRate::credits, the formula
     * Ujeebu bills AI by); self-hosted, or hosted when the pass has no rate it could read, dollars of AI (never credits on a
     * guessed rate).
     */
    private function cost(float $usd): string
    {
        $rate = ($this->hosted ?? \App\Lib\Account\Edition::isHosted()) ? $this->rate?->get() : null;
        if ($rate !== null) {
            $credits = $rate->credits($usd);
            return number_format($credits) . ' ' . ($credits === 1 ? 'credit' : 'credits') . ' of AI';
        }
        return \App\Lib\Account\Dollars::amount($usd) . ' of AI';
    }

    /** @return list<string> */
    public function drainNotices(): array
    {
        $n = $this->notices;
        $this->notices = [];
        return $n;
    }

    /** What the samples spent on AI this pass, in dollars. */
    public function usd(): float
    {
        return $this->usd;
    }

    /** @return array{checks: int, usd: float, sources: list<array<string, mixed>>} for the run's trace */
    public function trace(): array
    {
        return ['checks' => $this->checks, 'usd' => round($this->usd, 6), 'sources' => array_values($this->judged)];
    }
}

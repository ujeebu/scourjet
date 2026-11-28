<?php

declare(strict_types=1);

namespace App\Lib\Engine\Run;

use App\Lib\Engine\Thresholds;
use App\Lib\Harvester\Frontier\Cursor;
use App\Lib\LocalModels\{LocalModels, ModelsClient};

/**
 * The pages a search found, ranked against the request by a local reranker before they are read (the parked model_rank;
 * goals A and G: spend reads where the next usable row is likeliest). Qwen3-Reranker-0.6B on the models sidecar reads each
 * result as the search showed it (its title, its snippet, its address: Cursor param `result`, kept by Discoverer with the
 * switch on) against the request (its words, what one row is and its conditions), once a result, and gives the chance the
 * page lists or describes rows that meet it.
 *
 * The action model weighs a result page it has not read by factor(): its search's expected rows a credit times
 * models.rank_factor_low for a score of 0 up to models.rank_factor_high for 1, so of one search's pages the likeliest go first. A page
 * with no score (no result text, the sidecar down) weighs 1, as without the ranker; the sidecar not answering is said once.
 */
final class PageRanker
{
    public const SWITCH = 'model_rank';

    /** What the reranker is told it judges (Qwen3-Reranker is instruction-aware; English, as it was trained). */
    public const INSTRUCTION = 'Given a request for a list of entities, judge whether the web page, from its search result, lists or describes entities that meet the request';

    /** The result text kept on a listing cursor (Discoverer, with the switch on): its title and snippet. */
    public const PARAM = 'result';

    /** @var array<string, ?float> cursor id => its score (null: asked, none came) */
    private array $scores = [];
    /** @var list<string> what the ranker has to say (the sidecar did not answer), drained by the loop */
    private array $notices = [];
    public int $asked = 0;

    public function __construct(private readonly ModelsClient $models, private readonly string $query) {}

    public static function on(): bool
    {
        return \App\Lib\Harvester\Parked::on(self::SWITCH);
    }

    /** The pass's ranker: the request as the reranker reads it, the install's models (null: the switch is off). */
    public static function forPass(\App\Lib\Harvester\Domain\Dataset $d, array $planBody = []): ?self
    {
        if (!self::on()) { return null; }
        return new self(LocalModels::client(), self::query($d->objective, (array) $d->sources, $planBody));
    }

    /**
     * The request as the reranker reads it: its own words, then what one row is (the plan's or the search's entity type) and
     * its place when the search has one.
     *
     * @param array<string, mixed> $sources
     * @param array<string, mixed> $planBody
     */
    public static function query(string $objective, array $sources = [], array $planBody = []): string
    {
        $q = trim($objective);
        $type = trim((string) ($sources['entity_type'] ?? $planBody['entity_type'] ?? ''));
        if ($type !== '' && mb_stripos($q, $type) === false) { $q .= "\nEach row is: " . $type; }
        $place = is_string($sources['serp_location'] ?? null) ? trim($sources['serp_location']) : '';
        if ($place !== '' && mb_stripos($q, $place) === false) { $q .= "\nPlace: " . $place; }
        return $q;
    }

    /** A search result as the reranker reads it: its title, its snippet, its address. */
    public static function document(string $title, string $snippet, string $url): string
    {
        return trim(implode("\n", array_filter([trim($title), trim($snippet), trim($url)], 'strlen')));
    }

    /** The result text a listing cursor keeps (Discoverer): its title and snippet, cut to what the reranker needs. @param array<string, mixed> $link */
    public static function resultText(array $link): string
    {
        $text = trim((string) ($link['title'] ?? '') . "\n" . (string) ($link['description'] ?? $link['snippet'] ?? ''));
        return mb_substr($text, 0, 600);
    }

    /**
     * Scores the result pages among $cursors not scored yet, in one call: those with a result text, not read yet.
     *
     * @param iterable<Cursor> $cursors
     */
    public function scoreNew(iterable $cursors): void
    {
        $todo = [];
        foreach ($cursors as $c) {
            if ($c->kind !== Cursor::LISTING || $c->started() || array_key_exists($c->id(), $this->scores)) { continue; }
            $text = is_string($c->params[self::PARAM] ?? null) ? $c->params[self::PARAM] : '';
            if ($text === '') { continue; }
            [$title, $snippet] = array_pad(explode("\n", $text, 2), 2, '');
            $todo[$c->id()] = self::document($title, $snippet, $c->value);
        }
        if ($todo === []) { return; }
        $got = $this->models->rerank($this->query, array_values($todo), self::INSTRUCTION);
        $this->asked++;
        $ids = array_keys($todo);
        foreach ($ids as $k => $id) { $this->scores[$id] = $got !== null ? (float) $got[$k] : null; }
        if ($got === null && ($line = LocalModels::notice($this->models, 'Pages', 'were read in their search\'s order')) !== '') { $this->notices[] = $line; }
    }

    /** The cursor's score, 0 to 1 (null: none). */
    public function score(Cursor $c): ?float
    {
        return $this->scores[$c->id()] ?? null;
    }

    /** What a result page's expected rate is weighed by: factor_low at a score of 0 to factor_high at 1; 1 without a score. */
    public function factor(Cursor $c): float
    {
        $s = $this->score($c);
        if ($s === null) { return 1.0; }
        $low = (float) Thresholds::get('models.rank_factor_low');
        $high = (float) Thresholds::get('models.rank_factor_high');
        return $low + ($high - $low) * max(0.0, min(1.0, $s));
    }

    /** @return list<string> */
    public function drainNotices(): array
    {
        $n = $this->notices;
        $this->notices = [];
        return $n;
    }
}

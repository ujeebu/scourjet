<?php

declare(strict_types=1);

namespace App\Lib\Engine\Log;

use App\Lib\Account\Edition;
use App\Lib\Engine\DecidingModel;
use App\Lib\Engine\Plan\SourcePlan;
use App\Lib\Engine\Plan\SourcePlanPrompt;
use App\Lib\Engine\Run\Family;
use App\Lib\Engine\Run\Reconsider;
use App\Lib\Harvester\Domain\Dataset;
use App\Lib\Harvester\Domain\PlanVersion;
use App\Lib\Harvester\Entity\Normalizer;
use App\Lib\Harvester\Frontier\Cursor;
use App\Lib\Harvester\RunSummary;

/**
 * The fields of the planning log's `search` and `plan` lines, and the versions every one of them names: the planner's model,
 * the source plan's prompt (a hash of SourcePlanPrompt's file) and the reconsideration's, the deciding and reading models,
 * the thresholds (a hash of thresholds.json) and the source memory the pass started from (a hash of its snapshot). Written
 * whole: what a customer's line keeps of them is EventFields' to decide.
 */
final class PlanningFacts
{
    /** @var array<string, string> file => its hash, as read */
    private static array $hashes = [];

    /**
     * A v2 pass starting: the request, its columns, place and languages, its limits and the versions.
     *
     * @param array<string, mixed> $budget the pass's engine budget
     * @param ?array<string, mixed> $memory the source memory as the pass read it (V2Pass::snapshot)
     * @return array<string, mixed>
     */
    public static function search(Dataset $d, PlanVersion $plan, array $budget, ?array $memory, float $aiCapUsd, string $extractorModel, bool $fillOnly): array
    {
        $s = $d->sources;
        $request = trim($d->request) !== '' ? trim($d->request) : trim($d->objective);
        $actions = is_array($plan->body['v2']['actions'] ?? null) ? $plan->body['v2']['actions'] : [];
        return [
            'edition' => Edition::isHosted() ? 'hosted' : 'self-hosted',
            'engine' => 'v2',
            'dataset_id' => $d->id,
            'plan_id' => $plan->id,
            'plan_version' => $plan->version,
            'cycle' => $plan->cycle,
            'request' => ['text' => $request, 'objective' => trim($d->objective), 'chars' => mb_strlen($request), 'words' => self::words($request)],
            'constraints' => array_values(array_map(static fn($c): string => is_scalar($c) ? (string) $c : (string) json_encode($c), (array) ($s['constraints'] ?? []))),
            'row_kind' => is_string($s['entity_type'] ?? null) ? $s['entity_type'] : '',
            'columns' => self::columns($d->schema),
            'columns_count' => count($d->schema),
            'place' => is_scalar($s['serp_location'] ?? null) ? (string) $s['serp_location'] : implode(', ', array_map('strval', array_filter((array) ($s['serp_location'] ?? []), 'is_scalar'))),
            'place_country' => self::countries($s),
            'languages' => self::languages($s),
            'row_target' => isset($budget['target_rows']) ? (int) $budget['target_rows'] : null,
            'credit_budget' => isset($budget['max_credits']) ? (int) $budget['max_credits'] : null,
            'ai_cap_usd' => round($aiCapUsd, 6),
            // The pass's deadline as it ran: the time its run had left (EngineRunExecutor::passBudget, TimeLimit).
            'max_seconds' => isset($budget['max_seconds']) && is_numeric($budget['max_seconds']) ? (int) $budget['max_seconds'] : null,
            'fill_only' => $fillOnly,
            'plan_actions' => count($actions),
            'plan_fallback' => isset($plan->body['v2']['fallback']),
            'versions' => self::versions(is_string($plan->body['v2']['model'] ?? null) ? $plan->body['v2']['model'] : '', $memory, $extractorModel),
        ];
    }

    /**
     * The deciding call's answer as the plan body holds it (SourcePlanDrafter): each ranked action with its tool, family,
     * host, language, words or address, rank and the planner's reason; the call's cost; a fallback to v1's planner and why.
     *
     * @param array<string, mixed> $body the plan body drafted
     * @return array<string, mixed>
     */
    public static function plan(Dataset $d, array $body, float $usd, int $calls, int $tries, ?string $fallback, string $fallbackKind = ''): array
    {
        $own = self::ownLanguage($d->sources);
        $actions = [];
        foreach (array_values(array_filter((array) ($body['v2']['actions'] ?? []), 'is_array')) as $rank => $a) {
            $tool = (string) ($a['tool'] ?? '');
            $url = is_string($a['url'] ?? null) ? $a['url'] : '';
            $site = is_string($a['site'] ?? null) ? $a['site'] : '';
            $host = $site !== '' ? $site : ($url !== '' ? Family::bare(Cursor::hostOf($url)) : '');
            $actions[] = [
                'rank' => $rank,
                'tool' => $tool,
                'family' => self::familyOf($a, $own),
                'host' => $host,
                'language' => (string) ($a['language'] ?? ''),
                'place' => (string) ($a['place'] ?? ''),
                'place_country' => self::countries(['serp_location' => (string) ($a['place'] ?? '')]),
                'query' => (string) ($a['query'] ?? ''),
                'url' => $url,
                'role' => (string) ($a['role'] ?? ''),
                'fallback_tool' => (string) ($a['fallback'] ?? ''),
                'named' => !empty($a['pinned']),
                'reason' => (string) ($a['why'] ?? ''),
            ];
        }
        return [
            'edition' => Edition::isHosted() ? 'hosted' : 'self-hosted',
            'engine' => 'v2',
            'dataset_id' => $d->id,
            'one_row' => (string) ($body['v2']['one_row'] ?? ''),
            'named_count' => count((array) ($body['v2']['named'] ?? [])),
            'actions_count' => count($actions),
            'actions' => $actions,
            'notes' => array_values(array_map('strval', array_filter((array) ($body['v2']['notes'] ?? []), 'is_scalar'))),
            // What the plan holds beyond the ranked actions (a fallback's v1 plan): its searches and pages, counted.
            'queries_count' => count((array) ($body['queries'] ?? [])) + count((array) ($body['inputs'] ?? [])) + count((array) ($body['seeds'] ?? [])),
            'cost_usd' => round($usd, 6),
            'calls' => $calls,
            'tries' => $tries,
            'fallback' => $fallback !== null,
            'fallback_kind' => $fallback !== null ? $fallbackKind : null,
            'fallback_reason' => $fallback,
            'versions' => self::versions(is_string($body['v2']['model'] ?? null) ? $body['v2']['model'] : '', null, ''),
        ];
    }

    /**
     * A v2 pass's own totals at its end (its summary): its stop, credits, AI dollars, rows kept and what each family of
     * actions did (ActionModel::trace).
     *
     * @return array<string, mixed>
     */
    public static function passEnd(RunSummary $s, float $aiUsd): array
    {
        $v2 = is_array($s->retrospective['v2'] ?? null) ? $s->retrospective['v2'] : [];
        $families = [];
        foreach ((array) ($v2['families'] ?? []) as $f) {
            if (!is_array($f)) { continue; }
            $families[] = ['family' => (string) ($f['family'] ?? ''), 'family_type' => (string) ($f['type'] ?? '')]
                + array_intersect_key($f, array_flip(['steps', 'cost', 'rows', 'value', 'pages', 'started', 'settled', 'paid', 'left']));
        }
        return ['stop_reason' => $s->stopReason, 'stop_rule' => is_string($v2['stop_rule'] ?? null) ? $v2['stop_rule'] : null,
            'credits' => $s->totalCredits, 'ai_usd' => round($aiUsd, 6), 'rows_kept' => $s->totalRows, 'rounds' => count($s->iterations),
            'families' => $families]
            // What became of the pass's rows past the gate, per cause (Campaign\RowFates): counts only.
            + (is_array($s->retrospective['row_fates'] ?? null) ? ['row_fates' => array_map('intval', $s->retrospective['row_fates'])] : []);
    }

    /**
     * @param ?array<string, mixed> $memory
     * @return array<string, ?string>
     */
    public static function versions(string $plannerModel, ?array $memory, string $extractorModel): array
    {
        return [
            'planner_model' => $plannerModel !== '' ? $plannerModel : null,
            'prompt_version' => self::fileHash((string) (new \ReflectionClass(SourcePlanPrompt::class))->getFileName()),
            'reconsider_prompt_version' => Reconsider::promptVersion(),
            'deciding_model' => DecidingModel::name(),
            'extractor_model' => $extractorModel !== '' ? $extractorModel : null,
            'thresholds_hash' => self::fileHash(dirname(__DIR__, 3) . '/Config/engine/thresholds.json'),
            'memory_snapshot_id' => $memory !== null ? substr(sha1((string) json_encode($memory, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)), 0, 12) : null,
        ];
    }

    /**
     * The family a plan action's cursor will belong to (Run\Family): a search's type and its language when it is not the
     * search's own, a site's own search, a page's host.
     *
     * @param array<string, mixed> $a
     */
    public static function familyOf(array $a, string $ownLanguage): string
    {
        $tool = (string) ($a['tool'] ?? '');
        if (isset(SourcePlan::SEARCH_TOOLS[$tool])) {
            $lang = strtolower(trim((string) ($a['language'] ?? '')));
            return 'search:' . SourcePlan::SEARCH_TOOLS[$tool] . ($lang !== '' && $lang !== $ownLanguage ? ':' . $lang : '');
        }
        if (str_starts_with($tool, SourcePlan::SITE_SEARCH)) { return 'site:' . Family::bare((string) ($a['site'] ?? '')); }
        if ($tool === SourcePlan::SITE_WEB_SEARCH) { return 'search:search'; }
        if ($tool === SourcePlan::READ_LISTING) { return 'page:' . Family::bare(Cursor::hostOf((string) ($a['url'] ?? ''))); }
        // A data API action (data_apis): its API's family.
        if ($tool === SourcePlan::DATA_API) { return Family::DATA_API . ':' . strtolower((string) ($a['api'] ?? '')); }
        // A planned crawl (planner_crawl): its job and pages' family with v2_crawl on.
        if ($tool === SourcePlan::CRAWL_SITE) { return 'crawl:' . Family::bare((string) ($a['site'] ?? '') !== '' ? (string) $a['site'] : Cursor::hostOf((string) ($a['url'] ?? ''))); }
        return $tool;
    }

    /** @param list<mixed> $schema @return list<array{name: string, column_type: string, role: string, required: bool}> */
    private static function columns(array $schema): array
    {
        $out = [];
        foreach ($schema as $f) {
            [$name, $type, $role] = Normalizer::describe($f);
            $out[] = ['name' => $name, 'column_type' => $type !== '' ? $type : 'string', 'role' => $role, 'required' => !empty(((array) $f)['required'])];
        }
        return $out;
    }

    /** @param array<string, mixed> $s @return list<string> the search's place as two-letter country codes */
    private static function countries(array $s): array
    {
        try {
            return Normalizer::regionsFrom($s['serp_location'] ?? $s['location'] ?? null);
        } catch (\Throwable) {
            return [];
        }
    }

    /** @param array<string, mixed> $s @return list<string> the search's languages, as codes */
    private static function languages(array $s): array
    {
        $out = [];
        foreach ([...(array) ($s['serp_lang'] ?? []), ...(array) ($s['languages'] ?? [])] as $l) {
            $l = is_string($l) ? strtolower(trim($l)) : '';
            if (preg_match('/^[a-z]{2,3}(?:[-_][a-z0-9]{2,4})?$/', $l) === 1) { $out[] = $l; }
        }
        return array_values(array_unique($out));
    }

    /** @param array<string, mixed> $s */
    private static function ownLanguage(array $s): string
    {
        return strtolower((string) (is_array($s['serp_lang'] ?? null) ? (reset($s['serp_lang']) ?: '') : ($s['serp_lang'] ?? '')));
    }

    private static function words(string $s): int
    {
        return count(preg_split('/[^\p{L}\p{N}]+/u', $s, -1, PREG_SPLIT_NO_EMPTY) ?: []);
    }

    private static function fileHash(string $file): ?string
    {
        if (!isset(self::$hashes[$file])) {
            $h = is_file($file) ? sha1_file($file) : false;
            self::$hashes[$file] = $h !== false ? substr($h, 0, 12) : '';
        }
        return self::$hashes[$file] !== '' ? self::$hashes[$file] : null;
    }
}

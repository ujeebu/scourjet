<?php

declare(strict_types=1);

namespace App\Lib\Engine\Plan;

use App\Lib\Harvester\Domain\Dataset;
use App\Lib\Harvester\Domain\PlanVersion;

/**
 * The deciding model's prompt for a source plan (source-selection 6.1 and 6.2): the person's sources first, then the
 * tools, the ranked searches per language and the sites, each with a tool. Generic only (R10): it names no use case,
 * site or country; what it knows of sites comes from the arsenal and the memory, as data.
 */
final class SourcePlanPrompt
{
    public const SCHEMA = [
        'type' => 'object',
        'properties' => [
            'one_row' => ['type' => 'string'],
            'named' => ['type' => 'array', 'items' => ['type' => 'string']],
            'actions' => ['type' => 'array', 'items' => [
                'type' => 'object',
                'properties' => [
                    'tool' => ['type' => 'string', 'enum' => ['web_search', 'maps_search', 'jobs_search', 'news_search', 'videos_search', 'site_search', 'site_web_search', 'read_listing']],
                    'query' => ['type' => 'string'],
                    'site' => ['type' => 'string'],
                    'url' => ['type' => 'string'],
                    'language' => ['type' => 'string'],
                    'place' => ['type' => 'string'],
                    'role' => ['type' => 'string', 'enum' => ['lists_rows', 'holds_detail', '']],
                    'fallback' => ['type' => 'string'],
                    'named' => ['type' => 'boolean'],
                    'why' => ['type' => 'string'],
                ],
                'required' => ['tool', 'why'],
            ]],
            'notes' => ['type' => 'array', 'items' => ['type' => 'string']],
        ],
        'required' => ['one_row', 'named', 'actions'],
    ];

    public const SYSTEM = <<<'TXT'
You plan where a list-building search looks, and with which tool each source is read. The search builds rows of one kind of thing with the listed columns; every value must come from a page that shows it, so a source is good only when its pages show rows of this kind with the wanted columns.

Answer in this order:
1. one_row: what one row is, as a kind of thing with its criteria. Never a relation: for "the users of X" one row is a user of X, and the searches look for users, never for X's rivals.
2. named: the sources the request's own words name (sites, addresses, tools). Only those; never add your own here.
3. actions, best first. Each action is one tool on one target:
   - web_search, maps_search, jobs_search, news_search, videos_search: a search with its words; give its language (a short code) and place only when they differ from the search's own.
   - site_search: a site's own search, only for a site the tool list says has one; query is the words to type in it.
   - site_web_search: a web search on one site (site and query), for a site with no search of its own in the list.
   - read_listing: one page that lists many rows of this kind (url: its exact address; give one only when you are sure it exists).
   Mark the person's named sources with named: true and put them first. Give every site action a role (lists_rows: its pages list many rows with the columns; holds_detail: each row's own page there holds wanted columns) and a fallback tool.
4. Choose by expected verified rows per credit:
   - a rows search (maps, jobs) when its results are rows of this kind;
   - sites that list this kind of row with the wanted columns, read by their own search when they have one;
   - plain web searches always, in every language the rows' own pages are written in, from the most specific words to the broadest;
   - never a search type whose results are another kind of thing than one row.
5. Use what past searches remember: its figures were measured on earlier searches, not guessed. Prefer the sources with the fewest credits a kept row, and leave out what was left as unproductive. A site whose wanted columns are only on each entry's own page costs a page read for every row.
6. At most MAX_ACTIONS actions, the surest first. The engine tries the first action of each kind in your order, then runs more of what keeps the fullest rows for the fewest credits, until the budget or the stop rules end the pass: give enough for the budget.
7. notes: the assumptions the person should see on the plan, short.
TXT;

    /**
     * The answer's schema: SCHEMA, with the playbook patterns the request combines when the playbook is given (the parked
     * playbook_parts; off, the schema is SCHEMA, so recorded answers replay).
     *
     * @return array<string, mixed>
     */
    public static function schema(bool $playbook = false, bool $crawl = false, bool $dataApi = false): array
    {
        if (!$playbook && !$crawl && !$dataApi) { return self::SCHEMA; }
        $s = self::SCHEMA;
        if ($playbook) {
            $s['properties'] = ['patterns' => ['type' => 'array', 'items' => ['type' => 'string']]] + $s['properties'];
        }
        if ($crawl) {
            // A crawl of a site's section (the parked planner_crawl, offered by the arsenal: Arsenal::crawls): its tool, and the
            // address pattern of the pages that hold the rows after its start page (url).
            $item = &$s['properties']['actions']['items'];
            $item['properties']['tool']['enum'][] = SourcePlan::CRAWL_SITE;
            $props = [];
            foreach ($item['properties'] as $k => $v) {
                $props[$k] = $v;
                if ($k === 'url') { $props['pattern'] = ['type' => 'string']; }
            }
            $item['properties'] = $props;
            unset($item);
        }
        if ($dataApi) {
            // A data API's records (the parked data_apis, offered by the arsenal: Arsenal::dataApis): its tool, its id and its filters
            // (an object: each listed filter's name and value), after the address.
            $item = &$s['properties']['actions']['items'];
            $item['properties']['tool']['enum'][] = SourcePlan::DATA_API;
            $props = [];
            foreach ($item['properties'] as $k => $v) {
                $props[$k] = $v;
                if ($k === 'url') { $props['api'] = ['type' => 'string']; $props['filters'] = ['type' => 'object']; }
            }
            $item['properties'] = $props;
            unset($item);
        }
        return $s;
    }

    /**
     * What the system prompt asks of a data API, when the tool list offers one (the parked data_apis: Arsenal::dataApis): before the
     * other tools in the list of actions, as it is planned first. Off, the prompt is as it was.
     */
    public const DATA_API_STEP = "   - data_api: a data API listed under DATA APIS whose records are rows of this kind (api: its id; filters: an object of its listed filters, each filled from the request's own criteria: codes and countries as lists, a range of days as {\"from\": \"YYYY-MM-DD\", \"to\": \"YYYY-MM-DD\"}). Its records are structured and checked as any row: plan it first when one fits, and still plan web actions for what it does not cover (places outside its coverage, columns its fields lack).\n";

    /** Where DATA_API_STEP goes in the system prompt: first in the list of tools. */
    private const DATA_API_STEP_BEFORE = "   - web_search, maps_search, jobs_search, news_search, videos_search:";

    /**
     * What the system prompt asks of a crawl, when the tool list offers one (the parked planner_crawl: Arsenal::crawls): after
     * the listing read in the list of actions. Off, the prompt is as it was.
     */
    public const CRAWL_STEP = "   - crawl_site: a crawl of one site's section, only when the tool list offers it (url: its start page on the site; pattern: the address pattern of the pages that hold the rows, a path where * stands for one segment's text and ** for any depth, as /members/* or /directory/**).\n";

    /** Where CRAWL_STEP goes in the system prompt: after the listing read. */
    private const CRAWL_STEP_AFTER = "   - read_listing: one page that lists many rows of this kind (url: its exact address; give one only when you are sure it exists).\n";

    /**
     * What the system prompt asks of places and languages with multi_country_reading on (Entity\CountryGroups::SWITCH): a place
     * that is a group of countries is searched per country, in its language; a site of one country in that country's language.
     * Off, the prompt is as it was.
     */
    public const PLACE_RULES = "   - a PLACE that is a group of countries is no search location: give web searches a place, one of its countries (its two-letter code), with words in that country's language, the most populous countries first, as many as the actions allow; a web search in the request's own language with no place is searched in the group's country that writes it;\n"
        . "   - a site of one country (its address's country domain, or a site that serves one country) is searched in that country's language: the words of its site_search or site_web_search in it, not only in the request's;\n";

    /** Where PLACE_RULES go in the system prompt: after the rule on plain web searches. */
    private const PLACE_RULES_AFTER = "   - plain web searches always, in every language the rows' own pages are written in, from the most specific words to the broadest;\n";

    /** The heading of the countries of a place that is a group (multi_country_reading on). */
    public const GROUP_HEADING = 'THE PLACE IS A GROUP OF COUNTRIES, NOT ONE SEARCH LOCATION; its countries, the most populous first, with the languages their pages are written in:';

    /** Most countries of a group the prompt names (the most populous). */
    public const GROUP_LISTED = 12;

    /** Least share of a country's people who write a language for the prompt to name it as one its pages are written in. */
    private const GROUP_LANGUAGE_SHARE = 0.1;

    /** What the system prompt asks of the patterns, when the playbook is given (first, before one_row). */
    public const PATTERNS_STEP = "0. patterns: the PLAYBOOK patterns this request combines (a request may combine two, as rows of one kind that a named source lists); [] when none fits. Then follow their parts: they are curated defaults measured on earlier searches.\n";

    /** The heading of what earlier searches measured of reading hosts' pages (Engine\Access\ReadFacts), shown only when there is some. */
    public const READS_HEADING = 'READS THAT FAILED IN EARLIER SEARCHES (measured, per host and kind of page; "avoid": do not plan that kind of page there, reach the site another way, such as a web search on it or its own search, or use another source; the others failed once):';

    /** The heading of the reviewed plans of similar requests (PlanExamples), shown only when there are some. */
    public const EXAMPLES_HEADING = "REVIEWED PLANS OF SIMILAR REQUESTS (follow the reviewer's takes):";

    /**
     * @param list<string> $memory what past searches remember (Engine\Memory\SourceMemory::lines)
     * @param list<array{request: string, fixes: list<array{part: string, proposed: string, take: string}>}> $examples reviewed plans
     *        of similar requests (PlanExamples): none, and the message is as it was
     * @param list<string> $reads what earlier searches measured of reading hosts' pages (ReadFacts::lines; the parked
     *        read_failure_feedback): none, and the message is as it was
     * @param ?string $playbook the playbook's text (Playbook\Playbooks::promptText; the parked playbook_parts): null, and the
     *        messages are as they were
     * @param ?\App\Lib\Engine\Scout\ScoutAnswer $scout a quick first answer to the request (the parked scout_answer): its section
     *        after the request's lines (Scout\ScoutPrompt); null, and the messages are as they were
     * @return list<array{role: string, content: string}>
     */
    public static function messages(Dataset $d, Arsenal $arsenal, array $memory, int $maxActions, ?PlanVersion $previous = null, string $hints = '',
        array $examples = [], array $reads = [], ?string $playbook = null, ?\App\Lib\Engine\Scout\ScoutAnswer $scout = null): array
    {
        $s = $d->sources;
        $columns = [];
        foreach ((array) $d->schema as $f) {
            $f = (array) $f;
            $name = (string) ($f['name'] ?? '');
            if ($name === '') { continue; }
            $columns[] = $name . ' (' . (string) ($f['type'] ?? 'text') . (!empty($f['required']) ? ', required' : '') . ')';
        }
        $understood = is_array($s['understanding'] ?? null) ? $s['understanding'] : null;
        $lines = [
            'REQUEST: ' . trim($d->objective),
            'ONE ROW (the setup\'s reading): ' . self::join([$understood['kind'] ?? null, $s['entity_type'] ?? null])
                . (is_string($understood['criteria'] ?? null) && $understood['criteria'] !== '' ? '; in scope: ' . $understood['criteria'] : ''),
            'WORDS SOURCES USE FOR IT: ' . self::join((array) ($s['entity_terms'] ?? [])),
            'COLUMNS: ' . implode(', ', $columns),
            'PLACE: ' . self::join((array) ($s['serp_location'] ?? $s['location'] ?? [])),
            'LANGUAGE OF THE SEARCH: ' . self::join([is_array($s['serp_lang'] ?? null) ? reset($s['serp_lang']) : ($s['serp_lang'] ?? null)])
                . '; languages of its sources: ' . self::join((array) ($s['languages'] ?? [])),
            // A limit the person lifted (SearchState::NO_ROW_LIMIT, NO_CREDIT_LIMIT): every one there is; a pass's default credits.
            'ROWS WANTED: ' . (!empty($d->budget[\App\Lib\Harvester\Domain\SearchState::NO_ROW_LIMIT]) ? 'every one there is, no limit' : (int) ($d->budget['max_rows'] ?? 0))
                . '; credits for one pass: ' . (!empty($d->budget[\App\Lib\Harvester\Domain\SearchState::NO_CREDIT_LIMIT]) ? \App\Lib\Harvester\JobConfig::DEFAULT_MAX_CREDITS : (int) ($d->budget['max_credits'] ?? 0)),
        ];
        // A place that is a group of countries (multi_country_reading): its countries and their languages, after the place.
        $places = self::placeRules();
        if ($places && ($group = self::groupLine($s)) !== null) {
            array_splice($lines, 5, 0, [$group]);
        }
        // The choices the request's reading made where the request leaves them open (the person's answers, or its best guesses
        // shown on the plan): only when it made some, so a search without them is asked as before.
        $choices = \App\Lib\Harvester\Understanding\Assumptions::lines(\App\Lib\Harvester\Understanding\Assumptions::clean($understood['assumptions'] ?? []));
        if ($choices !== []) {
            array_splice($lines, 2, 0, ['SETTLED WITH THE PERSON (plan by these, as if the request said them): ' . implode('; ', $choices)]);
        }
        $typed = array_values(array_filter(array_map('strval', (array) ($s['seed_urls'] ?? [])), 'strlen'));
        if ($typed !== []) { $lines[] = 'SOURCES THE PERSON TYPED IN SETUP: ' . implode(', ', $typed); }
        if ($scout !== null) {
            // A quick first answer (scout_answer): its cited sites, pages and words, to plan with; never its rows.
            $lines[] = '';
            array_push($lines, ...\App\Lib\Engine\Scout\ScoutPrompt::lines($scout));
        }
        $lines[] = '';
        $lines[] = $arsenal->promptText();
        if ($reads !== []) {
            $lines[] = '';
            $lines[] = self::READS_HEADING;
            foreach ($reads as $r) { $lines[] = '- ' . $r; }
        }
        if ($playbook !== null && trim($playbook) !== '') {
            $lines[] = '';
            $lines[] = $playbook;
        }
        $lines[] = '';
        $lines[] = 'WHAT PAST SEARCHES OF THIS KIND REMEMBER (measured):' . ($memory === [] ? ' nothing yet' : "\n- " . implode("\n- ", $memory));
        if ($examples !== []) {
            $lines[] = '';
            array_push($lines, ...self::examples($examples));
        }
        if ($previous !== null) {
            $lines[] = '';
            $lines[] = 'THIS IS A NEW PLAN. THE PREVIOUS ONE: ' . json_encode(array_intersect_key($previous->body, ['queries' => 1, 'inputs' => 1, 'seeds' => 1, 'v2' => 1]), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        }
        if (trim($hints) !== '') {
            $lines[] = '';
            $lines[] = 'THE PERSON ASKED FOR THESE CHANGES: ' . trim($hints);
        }
        $system = $playbook !== null && trim($playbook) !== '' ? str_replace("Answer in this order:\n", "Answer in this order:\n" . self::PATTERNS_STEP, self::SYSTEM) : self::SYSTEM;
        if ($places) { $system = str_replace(self::PLACE_RULES_AFTER, self::PLACE_RULES_AFTER . self::PLACE_RULES, $system); }
        if ($arsenal->crawls()) { $system = str_replace(self::CRAWL_STEP_AFTER, self::CRAWL_STEP_AFTER . self::CRAWL_STEP, $system); }
        if ($arsenal->dataApis() !== []) { $system = str_replace(self::DATA_API_STEP_BEFORE, self::DATA_API_STEP . self::DATA_API_STEP_BEFORE, $system); }
        return [
            ['role' => 'system', 'content' => str_replace('MAX_ACTIONS', (string) $maxActions, $system)],
            ['role' => 'user', 'content' => implode("\n", $lines)],
        ];
    }

    /** Whether the prompt asks for places and languages per country (the parked multi_country_reading). */
    private static function placeRules(): bool
    {
        return \App\Lib\Harvester\Parked::on(\App\Lib\Harvester\Entity\CountryGroups::SWITCH);
    }

    /**
     * The countries of a search's place when it is a group of countries, the most populous first (at most GROUP_LISTED), each
     * with its name, code and the languages its pages are written in (Entity\CountryGroups: data, no country in code); null
     * when the place is no group.
     *
     * @param array<string, mixed> $s the search's sources
     */
    public static function groupLine(array $s): ?string
    {
        $groups = \App\Lib\Harvester\Entity\CountryGroups::standard();
        $members = $groups->members($s['serp_location'] ?? $s['location'] ?? null);
        if ($members === null) { return null; }
        $parts = [];
        foreach (array_slice($members, 0, self::GROUP_LISTED) as $code) {
            $name = class_exists(\Locale::class) ? (string) \Locale::getDisplayRegion('-' . $code, 'en') : '';
            $langs = $groups->languagesOf($code, self::GROUP_LANGUAGE_SHARE) ?: $groups->languagesOf($code);
            $parts[] = ($name !== '' && $name !== $code ? $name . ' ' : '') . '(' . $code . ($langs !== [] ? ': ' . implode(', ', $langs) : '') . ')';
        }
        $more = count($members) - count($parts);
        return self::GROUP_HEADING . ' ' . implode('; ', $parts) . ($more > 0 ? '; and ' . $more . ' more' : '');
    }

    /**
     * The reviewed plans as lines: each request, then each fixed part with what its plan proposed and the reviewer's take.
     *
     * @param list<array{request: string, fixes: list<array{part: string, proposed: string, take: string}>}> $examples
     * @return list<string>
     */
    private static function examples(array $examples): array
    {
        $lines = [self::EXAMPLES_HEADING];
        foreach (array_values($examples) as $i => $ex) {
            $lines[] = ($i + 1) . '. REQUEST: ' . trim((string) $ex['request']);
            foreach ($ex['fixes'] as $f) {
                $lines[] = '   - ' . $f['part'] . ': the plan proposed: ' . (trim($f['proposed']) !== '' ? trim($f['proposed']) : 'nothing')
                    . '. The reviewer\'s take: ' . trim($f['take']);
            }
        }
        return $lines;
    }

    /** @param list<mixed> $parts */
    private static function join(array $parts): string
    {
        $out = array_values(array_unique(array_filter(array_map(static fn($v): string => is_scalar($v) ? trim((string) $v) : '', $parts), 'strlen')));
        return $out === [] ? 'not said' : implode(', ', $out);
    }
}

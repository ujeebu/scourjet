<?php
namespace App\Lib\Harvester;

final class Plan
{
    /**
     * @param list<array{tool:string,params:array,purpose:string}> $steps
     * @param list<string|array{query:string,params:array<string,mixed>}|array{site:string,search:array<string,mixed>}> $seedQueries
     *        discovery inputs the planner generated: a query (or URL) string, a SERP query with its
     *        params (e.g. search_type), or a site search {site, search:{param: value}}
     * @param list<array<string,mixed>> $escalationLadder each {when:"missing:<field>", tool}
     * @param array<string,mixed> $stopConditions
     */
    public function __construct(
        public readonly string $discoveryMode,
        public readonly array $steps,
        public readonly array $seedQueries,
        public readonly array $escalationLadder,
        public readonly array $stopConditions,
        public readonly int $estimatedCredits,
        public readonly string $notes,
        /** What one row of the result is, in the planner's words from the request ('' when not said). */
        public readonly string $entityType = '',
        /** @var list<string> the list noun and at most three synonyms the sources use for the entity (the planner's) */
        public readonly array $entityTerms = [],
        /** @var ?array{name: string, qualifiers: array<string,string>} the one item the request names (Entity\ItemQualifiers), null for none */
        public readonly ?array $item = null,
    ) {}

    /** @param array<string,mixed> $a */
    public static function fromArray(array $a): self
    {
        return new self(
            discoveryMode: (string) ($a['discovery_mode'] ?? 'search'),
            steps: array_values((array) ($a['steps'] ?? [])),
            seedQueries: self::seeds((array) ($a['seed_queries'] ?? [])),
            escalationLadder: array_values((array) ($a['escalation_ladder'] ?? [])),
            stopConditions: (array) ($a['stop_conditions'] ?? []),
            estimatedCredits: (int) ($a['estimated_credits'] ?? 0),
            notes: (string) ($a['notes'] ?? ''),
            entityType: trim((string) (is_scalar($a['entity_type'] ?? null) ? $a['entity_type'] : '')),
            entityTerms: self::terms($a),
            item: \App\Lib\Harvester\Entity\ItemQualifiers::of($a['item'] ?? null),
        );
    }

    /** @return list<string> the plural (or a list given as entity_terms) and at most three synonyms */
    private static function terms(array $a): array
    {
        $raw = isset($a['entity_terms']) ? (array) $a['entity_terms']
            : [$a['entity_plural'] ?? '', ...array_slice(array_values(array_filter((array) ($a['entity_synonyms'] ?? []), static fn($v): bool => is_scalar($v) && trim((string) $v) !== '')), 0, 3)];
        return array_values(array_unique(array_filter(array_map(static fn($v): string => is_scalar($v) ? trim((string) $v) : '', $raw), 'strlen')));
    }

    /**
     * Seeds as discovery inputs: strings stay strings; {query, params} and {site, search} keep
     * their structure (a top-level search_type of a query joins its params); anything else is dropped.
     *
     * @param array<mixed> $raw
     * @return list<string|array<string,mixed>>
     */
    private static function seeds(array $raw): array
    {
        $out = [];
        foreach ($raw as $s) {
            if (is_scalar($s)) {
                $s = trim((string) $s);
                if ($s !== '') { $out[] = $s; }
                continue;
            }
            if (!is_array($s)) {
                continue;
            }
            if (is_string($s['site'] ?? null) && trim($s['site']) !== '' && is_array($s['search'] ?? null)) {
                $out[] = ['site' => strtolower(trim($s['site'])), 'search' => $s['search']];
                continue;
            }
            if (is_scalar($s['query'] ?? null) && trim((string) $s['query']) !== '') {
                $params = is_array($s['params'] ?? null) ? $s['params'] : [];
                if (is_string($s['search_type'] ?? null) && $s['search_type'] !== '' && !isset($params['search_type'])) {
                    $params['search_type'] = $s['search_type'];
                }
                $out[] = $params === [] ? trim((string) $s['query']) : ['query' => trim((string) $s['query']), 'params' => $params];
            }
        }
        return $out;
    }
}

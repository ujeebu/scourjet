<?php
namespace App\Lib\Harvester\Assist;

use App\Lib\Harvester\Knowledge\ToolCatalog;
use App\Lib\Harvester\Provider\ProviderCatalog;

/**
 * What a tool of a plan is, in plain words, for an answer (AssistContext): a plan card's source chip (PlanCard: a web search, a
 * typed search, a step's tool, a site's own search) named from the tool knowledge base (Knowledge\ToolCatalog: its label and
 * what it gives) and the provider that leads its endpoint's chain (Provider\ProviderCatalog, providers.yml). So a plan with
 * the tool serp.jobs says "Google Jobs searches through Ujeebu: Google Jobs postings as rows: ...", from data, never from a
 * list in code; hosted, "Google Jobs searches: Google Jobs postings as rows: ..." (no provider). A chip that names no tool (a
 * site, a seed page) has none.
 */
final class ToolNames
{
    /** The longest "what it gives" kept, in characters. */
    private const WHAT_MAX = 140;

    public function __construct(private readonly ToolCatalog $catalog, private readonly ?ProviderCatalog $providers = null) {}

    /** This install's: the synced guides with the curated catalog, and providers.yml. */
    public static function installed(): self
    {
        try {
            $providers = ProviderCatalog::installed();
        } catch (\Throwable) {
            $providers = null;
        }
        return new self(ToolCatalog::installed(), $providers);
    }

    /**
     * The chip ($kind, $value as PlanCard::sites gives them) in plain words: "{label} through {provider}: {what}", '' when it
     * names no tool the catalog knows.
     */
    public function of(string $kind, string $value): string
    {
        foreach (self::ids($kind, $value) as $id) {
            if (($said = $this->tool($id)) !== '') { return $said; }
        }
        return '';
    }

    /** The tool $id of the catalog (a plan card's source line's: PlanSources) in plain words, as of() says it; '' when the catalog has none. */
    public function tool(string $id): string
    {
        $t = $this->catalog->tool($id);
        if ($t === null) { return ''; }
        $what = trim((string) ($t['what'] ?? ''));
        $what = mb_strlen($what) > self::WHAT_MAX ? rtrim(mb_substr($what, 0, self::WHAT_MAX - 3), ' ,;:') . '...' : $what;
        // The hosted edition names no provider (as the plan card's Reading lines, PlanReading; the operator, 2026-12-06), so an
        // answer can't either.
        $by = \App\Lib\Account\Edition::isHosted() ? '' : $this->provider((string) ($t['endpoint'] ?? ''));
        return trim((string) $t['label']) . ($by !== '' ? ' through ' . $by : '') . ($what !== '' ? ': ' . $what : '');
    }

    /** The catalog ids a chip may be, the closest first. @return list<string> */
    private static function ids(string $kind, string $value): array
    {
        $tool = (string) strstr($value . '|', '|', true);
        return match ($kind) {
            'web' => ['serp:search'],
            'input_type' => ['serp:' . $value],
            'site_search' => ['site_search:' . $value, 'scrape:site_search'],
            // A step's tool (serp.jobs, scrape.css, extract.article): its typed id, then its endpoint's.
            'step' => str_contains($tool, '.') ? [str_replace('.', ':', $tool), (string) strstr($tool, '.', true)] : [$tool],
            default => [],
        };
    }

    /**
     * The provider of a tool's endpoint (providers.yml): a provider's own endpoint (serper) is that provider; a path of the API
     * (/serp) is the type of the instance that leads its endpoint's chain, else (a path with no chain of its own: /markdown)
     * of the first instance with an API address. '' when none is known.
     */
    private function provider(string $endpoint): string
    {
        if ($endpoint === '' || $this->providers === null) { return ''; }
        $instances = $this->providers->instances();
        if (!str_starts_with($endpoint, '/')) {
            foreach ($instances as $i) { if ($i->type === $endpoint) { return $i->display(); } }
            return '';
        }
        foreach ($this->providers->availableFor((string) strtok(ltrim($endpoint, '/'), '/')) as $name) {
            try { return $this->providers->instance((string) $name)->display(); } catch (\InvalidArgumentException) { continue; }
        }
        foreach ($instances as $i) { if ($i->baseUri !== null) { return $i->display(); } }
        return '';
    }
}

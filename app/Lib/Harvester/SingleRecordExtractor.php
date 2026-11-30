<?php
namespace App\Lib\Harvester;

use App\Lib\Harvester\Extract\PageFields;
use App\Lib\Harvester\Extract\StructuredData;
use App\Lib\Harvester\Llm\Llm;
use App\Lib\Harvester\Provider\ScrapeProvider;
use App\Lib\Harvester\Read\PageReader;

/**
 * Turns ANY single page (a product page, a practice homepage, a profile) into ONE record,
 * SCHEMA-AWARE — it extracts the job's own fields, not a fixed contact shape. Deterministic-first:
 * scrape once, pull structured commerce data (JSON-LD/microdata: name/price/availability/sku) and
 * contact markers (phone/email/address) via StructuredData + PageFields. If the record is still
 * thin (no identity field OR no value/contact field), fall back to one cheap LLM extraction of
 * the schema fields. Quality gate: keep only if it has ≥1 identity field AND ≥1 value-or-contact
 * field; otherwise null (drops identity-only / urls-only noise).
 *
 * A page whose site has a Ujeebu recipe (see useReader) is read with that recipe first; the
 * scrape + deterministic + LLM path runs when no recipe answers.
 *
 * When $objective and/or $location are provided, the LLM prompt gains context about the target,
 * and the LLM is also used to verify records that have an address-role field — if the LLM returns
 * all-empty for those, the record is considered off-target and dropped.
 */
final class SingleRecordExtractor
{
    /** @var list<string> */
    private readonly array $fieldNames;
    /** @var array<string,string> name => role */
    private readonly array $roles;
    /** @var array<string,string> name => type (lowercased), only populated for Field-object schemas */
    private readonly array $types;
    /** True when no schema was provided — back-compat: always inject url into output */
    private readonly bool $defaultSchema;

    /** Reads recipe-backed pages (recipe only: the generic path below stays the fallback). */
    private ?PageReader $reader = null;

    /**
     * @param list<Field>|list<string> $schema Field objects (preferred) or legacy list<string> of
     *        field names. Empty list = default contact schema (name, phone, email, address).
     */
    public function __construct(
        private readonly ScrapeProvider $scraper,
        private readonly ?Llm $llm = null,
        private readonly string $model = '',   // '' : Llm\Models::fast(), the setting's
        private readonly array $schema = [],
        private readonly int $maxInputChars = 12000,
        private readonly string $objective = '',
        private readonly string $location = '',
        /** The run's LLM spend: once its cap is reached no LLM call is made (the deterministic record stands). */
        private readonly ?LlmMeter $llmMeter = null,
    ) {
        $this->defaultSchema = ($schema === []);
        [$this->fieldNames, $this->roles, $this->types] = $this->resolveSchema($schema);
    }

    /**
     * Resolve the $schema param into (fieldNames, roles, types).
     * Accepts:
     *   - list<Field>  — new role-aware path (types populated from Field::type)
     *   - list<string> — legacy path (names only); roles inferred, types empty
     *   - []           — default schema: name/phone/email/address with inferred roles, types empty
     *
     * @return array{list<string>, array<string,string>, array<string,string>}
     */
    private function resolveSchema(array $schema): array
    {
        if ($schema === []) {
            // Default schema: contact/identity shape used before roles were introduced
            $defaults = ['name', 'phone', 'email', 'address'];
            $roles = [];
            foreach ($defaults as $name) {
                $roles[$name] = Field::inferRole($name, 'string');
            }
            return [$defaults, $roles, []];
        }

        // Detect whether we got Field objects or plain strings
        if (is_string($schema[0])) {
            /** @var list<string> $schema */
            $roles = [];
            foreach ($schema as $name) {
                $roles[$name] = Field::inferRole($name, 'string');
            }
            return [$schema, $roles, []];
        }

        /** @var list<Field> $schema */
        $names = [];
        $roles = [];
        $types = [];
        foreach ($schema as $field) {
            $names[] = $field->name;
            $roles[$field->name] = $field->role;
            $types[$field->name] = strtolower($field->type);
        }
        return [$names, $roles, $types];
    }

    public function useReader(?PageReader $reader): void
    {
        $this->reader = $reader;
    }

    /** The country each page is read from (Read\PageCountry; null: none is sent). */
    private ?\App\Lib\Harvester\Read\PageCountry $country = null;

    public function useCountry(?\App\Lib\Harvester\Read\PageCountry $country): void
    {
        $this->country = $country;
    }

    /**
     * @param array{skip_recipe?:bool,settings?:array<string,mixed>,text?:string} $opts skip_recipe: the
     *        caller already read this page with the site's recipe and got nothing, so asking it again
     *        would only pay twice; settings: extra request settings for the host's access policy
     *        (auto_proxy…); text: the page as the caller already fetched it (its markdown or HTML) — the
     *        record is read from it, with no recipe call and no fetch
     * @return array<string,mixed>|null the record (only the job's schema fields) or null if unusable
     */
    public function extract(string $url, array $opts = []): ?array
    {
        $settings = is_array($opts['settings'] ?? null) ? $opts['settings'] : [];
        $text = is_string($opts['text'] ?? null) && trim($opts['text']) !== '' ? $opts['text'] : null;
        $viaRecipe = $text === null && empty($opts['skip_recipe']) ? $this->recipeRecord($url, $settings) : null;
        if ($viaRecipe !== null) {
            return $viaRecipe;
        }
        if ($text !== null) {
            $html = $text;
        } else {
            try {
                // Rendered, or read as served first when the page role renders only a page that needs it (Settings\Routing).
                $opts = array_merge($settings, ['js' => \App\Lib\Settings\Routing::current()?->pagesStartPlain() ? 0 : 1]);
                $html = $this->scraper->fetch($url, $this->country?->apply($url, $opts) ?? $opts);
            } catch (\Throwable $e) {
                return null;   // a slow/failed page must never abort the run
            }
        }

        // Deterministic: structured commerce data (name/price/availability/sku) + contact markers.
        $sd = StructuredData::product($html);
        $rawDet = array_filter([
            'name'         => $sd['name'] ?? StructuredData::entityName($html, $this->schema, $this->objective) ?? PageFields::name($html),
            'price'        => $sd['price'] ?? null,
            'availability' => $sd['availability'] ?? null,
            'sku'          => $sd['sku'] ?? null,
            'phone'        => PageFields::phone($html),
            'email'        => PageFields::email($html),
            'address'      => PageFields::address($html),
        ], static fn($v) => $v !== null && $v !== '');

        // Host-name guard: if the scraped name looks like the page host (e.g. "ExampleDirectory.test"
        // for "www.exampledirectory.test"), it is not a real entity identity — blank it out so the
        // LLM fallback can try for a real name (and the gate will drop the row if none is found).
        if (isset($rawDet['name']) && $this->nameResemblesHost($rawDet['name'], $url)) {
            unset($rawDet['name']);
        }

        $rec = $this->onlySchemaFields($rawDet);

        // Identity aliasing: if deterministic scraped a 'name' value but the schema has no
        // field literally named 'name', assign it to the first identity-role field that is empty.
        if (isset($rawDet['name']) && !isset($rec['name'])) {
            $scrapedName = $rawDet['name'];
            foreach ($this->fieldNames as $fn) {
                if (($this->roles[$fn] ?? 'value') === 'identity' && empty($rec[$fn])) {
                    $rec[$fn] = $scrapedName;
                    break;
                }
            }
        }

        // Type-driven value aliasing (1b): for each commerce type we can extract deterministically
        // (price/availability/sku), if the raw deterministic map has it but the schema field for
        // that data has a foreign name (e.g. 'preis' typed 'price'), assign it now — no LLM needed.
        foreach (['price' => 'price', 'availability' => 'availability', 'sku' => 'sku'] as $detKey => $matchType) {
            if (!isset($rawDet[$detKey]) || $rawDet[$detKey] === '') {
                continue;
            }
            foreach ($this->fieldNames as $fn) {
                if (($this->types[$fn] ?? '') === $matchType
                    && ($this->roles[$fn] ?? 'value') === 'value'
                    && empty($rec[$fn])
                ) {
                    $rec[$fn] = $rawDet[$detKey];
                    break;
                }
            }
        }

        // Determine LLM triggers:
        //   1. thinness: no identity OR no value/contact field
        //   2. location verification: location set AND record has a non-empty address-role field
        $thin = !$this->hasIdentity($rec) || !$this->hasValueField($rec);
        $locationTrigger = $this->location !== '' && $this->hasAddressRoleField($rec);

        if ($this->llm !== null && !$this->llmMeter?->overBudget() && ($thin || $locationTrigger)) {
            $llmResult = $this->llmExtract($html);

            if ($locationTrigger) {
                // Location-verification: if LLM returned all-empty → off-target → drop.
                if ($this->isAllEmpty($llmResult)) {
                    return null;
                }
                // Merge LLM result over deterministic (LLM wins for name/identity to avoid taglines).
                $rec = $this->onlySchemaFields(array_merge($rec, array_filter(
                    $llmResult,
                    static fn($v) => is_string($v) && trim($v) !== '',
                )));
            } else {
                // Thinness-only fallback: keep deterministic values, LLM fills gaps.
                $rec = $this->onlySchemaFields(array_merge($llmResult, $rec));
            }
        }

        // Quality gate: a real record needs ≥1 identity field AND ≥1 value/contact field.
        if (!$this->hasIdentity($rec) || !$this->hasValueField($rec)) {
            return null;
        }

        // URL assignment: always inject for back-compat (default schema); otherwise only if
        // the schema has a url/meta field.
        if ($this->defaultSchema) {
            $rec['url'] = $url;   // the source URL is always recorded (provenance) for default schema
        } else {
            $urlField = $this->findUrlField();
            if ($urlField !== null) {
                $rec[$urlField] = $url;
            }
            // If the schema has no url field at all, do NOT inject url into the output.
        }

        return $rec;
    }

    /**
     * The record from the site's recipe, when one matches the URL and its answer passes the
     * quality gate; null otherwise (and on any failure: the generic path then runs).
     * @return array<string,mixed>|null
     */
    private function recipeRecord(string $url, array $settings = []): ?array
    {
        if ($this->reader === null) {
            return null;
        }
        try {
            $read = $this->reader->read($url, $this->defaultSchema ? $this->fieldNames : $this->schema, 'record', array_filter(['recipe_only' => true, 'settings' => $settings]));
        } catch (\Throwable $e) {
            error_log('SJ single record: recipe read of ' . $url . ' failed: ' . $e->getMessage());
            return null;
        }
        foreach ((array) ($read['errors'] ?? []) as $err) {
            error_log('SJ single record: ' . (string) ($err['stage'] ?? 'read') . ' failed for ' . $url . ': ' . (string) ($err['error'] ?? ''));
        }
        $rec = $this->onlySchemaFields((array) ($read['entries'][0] ?? []));
        if (!$this->hasIdentity($rec) || !$this->hasValueField($rec)) {
            return null;
        }
        $urlField = $this->defaultSchema ? 'url' : $this->findUrlField();
        if ($urlField !== null) {
            $rec[$urlField] = $url;
        }
        return $rec;
    }

    /** @param array<string,mixed> $rec @return array<string,mixed> */
    private function onlySchemaFields(array $rec): array
    {
        return array_intersect_key($rec, array_flip($this->fieldNames));
    }

    /**
     * Find the url-provenance field: first field whose role is 'meta' and name is 'url',
     * then any field whose role is 'meta', then any field named 'url'.
     */
    private function findUrlField(): ?string
    {
        // Prefer role=meta AND name=url
        foreach ($this->fieldNames as $fn) {
            if ($fn === 'url' && ($this->roles[$fn] ?? '') === 'meta') return $fn;
        }
        // Any meta field
        foreach ($this->fieldNames as $fn) {
            if (($this->roles[$fn] ?? '') === 'meta') return $fn;
        }
        // Field named url (legacy string-schema path — role may be meta or inferred)
        if (in_array('url', $this->fieldNames, true)) return 'url';
        return null;
    }

    /**
     * True if ≥1 field with role 'identity' has a non-empty value.
     * Falls back to: 'name' field non-empty when no identity-role field exists (back-compat).
     */
    private function hasIdentity(array $rec): bool
    {
        $hasIdentityRole = false;
        foreach ($this->fieldNames as $fn) {
            if (($this->roles[$fn] ?? 'value') === 'identity') {
                $hasIdentityRole = true;
                if (!empty($rec[$fn])) return true;
            }
        }
        if (!$hasIdentityRole) {
            // Back-compat: no field has role identity → fall back to 'name'
            return !empty($rec['name']);
        }
        return false;
    }

    /**
     * True if ≥1 field with role 'value' or 'contact' has a non-empty value.
     * Falls back to: ≥1 non-identity, non-meta field non-empty, when no value/contact roles exist.
     */
    private function hasValueField(array $rec): bool
    {
        $hasValueOrContactRole = false;
        foreach ($this->fieldNames as $fn) {
            $role = $this->roles[$fn] ?? 'value';
            if ($role === 'value' || $role === 'contact') {
                $hasValueOrContactRole = true;
                if (!empty($rec[$fn])) return true;
            }
        }
        if (!$hasValueOrContactRole) {
            // Back-compat: no value/contact role field → any non-identity, non-meta field
            foreach ($rec as $k => $v) {
                $role = $this->roles[$k] ?? 'value';
                if ($role !== 'identity' && $role !== 'meta' && $v !== null && $v !== '') {
                    return true;
                }
            }
        }
        return false;
    }

    /**
     * True if the record has at least one non-empty field whose role is 'address', 'contact',
     * or whose name/type indicates an address (role = 'contact' covers phone/email/address).
     * More specifically: true if any field with role='contact' is non-empty.
     */
    private function hasAddressRoleField(array $rec): bool
    {
        foreach ($this->fieldNames as $fn) {
            $role = $this->roles[$fn] ?? 'value';
            if ($role === 'contact' && !empty($rec[$fn])) {
                return true;
            }
            // Also check type = 'address' explicitly
            if (($this->types[$fn] ?? '') === 'address' && !empty($rec[$fn])) {
                return true;
            }
        }
        return false;
    }

    /** True if every value in the array is an empty string or null. */
    private function isAllEmpty(array $data): bool
    {
        foreach ($data as $v) {
            if (is_string($v) && trim($v) !== '') {
                return false;
            }
            if ($v !== null && !is_string($v)) {
                return false;
            }
        }
        return true;
    }

    /** @return array<string,mixed> */
    private function llmExtract(string $html): array
    {
        $text = $this->toText($html);
        if ($text === '') {
            return [];
        }
        $props = [];
        foreach ($this->fieldNames as $f) {
            $props[$f] = ['type' => 'string'];
        }
        // Column names the provider refuses as top-level keys are asked under one object (Extract\RecordSchema).
        $shape = \App\Lib\Harvester\Extract\RecordSchema::of($props);
        $schema = $shape->schema;

        $system = 'Extract the single record described by this web page as JSON with '
            . 'exactly these fields: ' . implode(', ', $this->fieldNames) . '.' . $shape->promptLine() . ' Use an empty string for '
            . 'any field not present. Do not invent data; only use what is on the page.';
        // Parked evidence_gate: a field only from what the page shows (its values are then checked on the page by rules).
        if (\App\Lib\Engine\Evidence\EvidenceGate::on()) { $system .= ' ' . \App\Lib\Engine\Evidence\EvidenceGate::READER_LINE; }

        // Append objective + location context when provided.
        if ($this->objective !== '' || $this->location !== '') {
            $context = [];
            if ($this->objective !== '') {
                $context[] = 'OBJECTIVE: ' . $this->objective . '.';
            }
            if ($this->location !== '') {
                $context[] = 'TARGET LOCATION: ' . $this->location . '.';
            }
            $context[] = 'Use the entity\'s proper business/organization name, never a slogan/tagline/marketing phrase.'
                . ' If the page\'s primary entity is NOT located in or relevant to the target location,'
                . ' or does not match the objective (e.g. it is a directory/aggregator, or a global brand\'s office'
                . ' in a different city), return ALL fields empty.';
            $system .= ' ' . implode(' ', $context);
        }

        try {
            $out = $this->llm->extract($schema, [
                ['role' => 'system', 'content' => $system],
                ['role' => 'user', 'content' => "PAGE TEXT:\n" . $text],
            ], ['model' => $this->model !== '' ? $this->model : \App\Lib\Harvester\Llm\Models::fast()]);
        } catch (\Throwable $e) {
            return [];
        }
        $out = $shape->record($out);
        return array_filter(
            array_intersect_key($out, array_flip($this->fieldNames)),
            static fn($v) => is_string($v) && trim($v) !== '',
        );
    }

    /**
     * True when the given name looks like the page host (i.e. it is a directory/aggregator site
     * name rather than a real entity identity).
     *
     * Comparison is case-insensitive. Both sides are stripped of a leading "www." and the name
     * is also trimmed of surrounding whitespace. The check passes when the bare name equals,
     * contains, or is contained-in the bare host — covering all of:
     *   - "ExampleDirectory.test" vs host "www.exampledirectory.test"   (equal after normalise)
     *   - "Find a listing on exampledirectory.test"                     (host contained in name)
     *   - "exampledirectory"                                            (name contained in host)
     */
    private function nameResemblesHost(string $name, string $url): bool
    {
        $name = strtolower(trim($name));
        if ($name === '') {
            return false;
        }
        $parsed = parse_url($url);
        $host = strtolower((string) ($parsed['host'] ?? ''));
        if ($host === '') {
            return false;
        }
        // Strip leading www. from both sides
        $bareName = preg_replace('/^www\./', '', $name) ?? $name;
        $bareHost = preg_replace('/^www\./', '', $host) ?? $host;
        if ($bareName === '' || $bareHost === '') {
            return false;
        }
        // Equal, name contains host, or host contains name
        return $bareName === $bareHost
            || str_contains($bareName, $bareHost)
            || str_contains($bareHost, $bareName);
    }

    private function toText(string $html): string
    {
        // 1c: Extract JSON-LD blocks BEFORE stripping scripts so the LLM sees structured data.
        $jsonLdTexts = [];
        if (preg_match_all('#<script[^>]+type=["\']application/ld\+json["\'][^>]*>(.*?)</script>#is', $html, $m)) {
            foreach ($m[1] as $blob) {
                $blob = trim($blob);
                if ($blob !== '') {
                    $jsonLdTexts[] = $blob;
                }
            }
        }

        // Strip all scripts (including JSON-LD now extracted above), styles, noscript.
        $html = preg_replace('#<(script|style|noscript)[^>]*>.*?</\1>#is', ' ', $html) ?? $html;
        $text = trim(preg_replace('/\s+/u', ' ', strip_tags($html)) ?? '');

        // Append extracted JSON-LD content so the LLM can use structured commerce data.
        if ($jsonLdTexts !== []) {
            $appended = "\n\nSTRUCTURED DATA (JSON-LD):\n" . implode("\n", $jsonLdTexts);
            $combined = $text . $appended;
        } else {
            $combined = $text;
        }

        return mb_substr($combined, 0, $this->maxInputChars);
    }
}

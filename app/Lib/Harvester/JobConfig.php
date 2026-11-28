<?php
namespace App\Lib\Harvester;

use Symfony\Component\Yaml\Yaml;

final class JobConfig
{
    /** A pass's credit cap when the job sets none. */
    public const DEFAULT_MAX_CREDITS = 4000;
    /** Rounds a pass may run (a safety net: a pass normally ends on its time, credits or sources). */
    public const DEFAULT_MAX_ITERATIONS = 60;

    /** @param list<Field> $schema */
    private function __construct(
        private readonly string $objective,
        private readonly array $schema,
        private readonly array $sources,
        private readonly array $budget,
        private readonly array $models,
        private readonly array $output,
        private readonly array $dedupKey,
        private readonly string $planMode,
        private readonly bool $semanticFilter,
        private readonly array $providers = [],
        private readonly string $rowMode = 'collect',
        private readonly bool $dedupKeyUserSet = false,
    ) {}

    public static function fromFile(string $path): self
    {
        if (!is_readable($path)) {
            throw new InvalidJobConfigException("Job config not readable: $path");
        }
        return self::fromArray(Yaml::parseFile($path) ?? []);
    }

    /** @param array<string,mixed> $a */
    public static function fromArray(array $a): self
    {
        if (empty($a['objective']) || !is_string($a['objective'])) {
            throw new InvalidJobConfigException('Job config requires a non-empty "objective".');
        }
        if (empty($a['schema']) || !is_array($a['schema'])) {
            throw new InvalidJobConfigException('Job config requires a non-empty "schema".');
        }
        $fields = [];
        foreach ($a['schema'] as $f) {
            if (empty($f['name'])) {
                throw new InvalidJobConfigException('Every schema field needs a "name".');
            }
            $fields[] = new Field(
                name: $f['name'],
                type: $f['type'] ?? 'string',
                required: (bool) ($f['required'] ?? false),
                priority: $f['priority'] ?? 'med',
                validator: $f['validator'] ?? null,
                rules: Field::valueRules((string) $f['name'], (array) ($f['rules'] ?? [])),
                role: $f['role'] ?? null,
                // A condition column's mark, as the drafter set it (Validators\RequestConditions::mark).
                condition: \App\Lib\Harvester\Validators\RequestConditions::mark($f)['condition'],
                expected: \App\Lib\Harvester\Validators\RequestConditions::mark($f)['expected'],
            );
        }
        return new self(
            objective: $a['objective'],
            schema: $fields,
            sources: array_merge(['mode' => 'search'], $a['sources'] ?? []),
            budget: array_merge(
                ['max_credits' => self::DEFAULT_MAX_CREDITS, 'max_iterations' => self::DEFAULT_MAX_ITERATIONS, 'target_rows' => 0,
                 // max_seconds: wall-clock deadline so a run can't hang for hours (0/absent → engine default).
                 'max_seconds' => 1800,
                 // plateau_tolerance_pct: halt when this % of planned seeds yield no new rows (bad/dead
                 // seeds). Seed-relative, not row-scaled. Legacy patience/min_new_pct kept for old configs.
                 'plateau_tolerance_pct' => 30, 'plateau_patience' => 2, 'plateau_min_new_pct' => 5, 'warn_credits_at' => 0],
                $a['budget'] ?? []
            ),
            models: array_merge(
                ['synthesizer' => \App\Lib\Harvester\Llm\Models::strong(), 'planner' => \App\Lib\Harvester\Llm\Models::strong(),
                 'judge' => \App\Lib\Harvester\Llm\Models::fast(), 'evaluator' => \App\Lib\Harvester\Llm\Models::strong(),
                 'interpreter' => \App\Lib\Harvester\Llm\Models::strong()],
                $a['models'] ?? []
            ),
            output: array_merge(['csv_columns' => [], 'export_partials' => false], $a['output'] ?? []),
            dedupKey: $a['dedup_key'] ?? ['name'],
            planMode: $a['plan_mode'] ?? 'confirm',
            semanticFilter: (bool) ($a['semantic_filter'] ?? false),
            providers: (array) ($a['providers'] ?? []),
            rowMode: strtolower((string) ($a['row_mode'] ?? 'collect')),
            // A key written into the config is the author's own; the ['name'] fallback is not.
            dedupKeyUserSet: (bool) ($a['dedup_key_user_set'] ?? array_key_exists('dedup_key', $a)),
        );
    }

    public function objective(): string { return $this->objective; }
    /** @return list<Field> */
    public function schema(): array { return $this->schema; }
    public function sources(): array { return $this->sources; }
    public function budget(): array { return $this->budget; }
    public function models(): array { return $this->models; }
    public function output(): array { return $this->output; }
    public function dedupKey(): array { return $this->dedupKey; }
    /** The duplicate key is the user's own rule (merges unconditionally), not a default. */
    public function dedupKeyUserSet(): bool { return $this->dedupKeyUserSet; }
    public function planMode(): string { return $this->planMode; }
    public function semanticFilter(): bool { return $this->semanticFilter; }
    /** @return array<string,list<string>> endpoint => ordered instance names ([] = inherit catalog) */
    public function providers(): array { return $this->providers; }
    /** 'collect' (default) or 'monitor' — ConfigSynthesizer may emit 'monitor'; P3 not yet built. */
    public function rowMode(): string { return $this->rowMode; }
}

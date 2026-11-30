<?php
namespace App\Test\Eval\Battery;

use App\Lib\Engine\{DecidingModel, EngineChoice, Thresholds};
use App\Lib\Harvester\{Parked, Strictness};
use App\Lib\Harvester\Domain\{SearchState, TimeLimit};
use App\Lib\Harvester\Llm\{Effort, ModelPrices, Models};

/**
 * How a battery run runs its cases (bin/battery.php --mode, --planner): the models each role asks, the engine features on,
 * and the limits each case's search gets.
 *
 * selfhosted (the default, as before): the install's own settings. The deciding model is the self-hosted edition's
 * (Engine\DecidingModel: the strong model, claude-sonnet-5-5), request clarity (understand_first) as the environment
 * sets it (on as committed since 2026-11-30, as a self-hosted install asks; SJ_FEATURES_OFF=understand_first in the caller's
 * environment runs the battery as it ran before that day), and each case's own caps from battery.json (rows, page credits,
 * one pass, its time, its pass's AI). The caller's environment is left as it is; its questions are answered from each case
 * in either mode.
 *
 * production: as scourjet.com runs a new search, on this install. Every model is the hosted edition's: the deciding model
 * harvester.yml engine.deciding_model (claude-fable-5-2), the other roles the same models in both editions (roles());
 * understand_first on, the engine switches, effort and engine as committed (production's environment file sets only
 * SJ_FEATURES_ON=understand_first: deploy/production/README.md, section 9). Each case gets production's default limits
 * (Domain\SearchState::defaultLimits, Domain\TimeLimit), not its battery caps: its own row target, the 20-minute time
 * limit of the whole run, up to 10 passes, production's default credit limit (3,000) as the only credit limit (its "ask me
 * past" limit raised to it: no person presses Go ahead in the battery), and a pass's AI capped at what production's default
 * credit limit holds of AI at the start of a run (3,000 credits at the hosted 3,333 credits a dollar: $0.90), so a
 * reconsideration on the dearest deciding model (about $0.55 held, on Fable) is made as on production. The battery holds
 * each case's passes to an AI room (battery.json modes.production.case_ai_usd): the search is stopped once they reach it.
 * The hosted edition itself (accounts, billing, its credit limit counting AI) is not run: the AI is held in dollars instead.
 *
 * --planner=<model> changes only the deciding model's calls (the source plan and its one retry, the reconsiderations
 * between batches), in either mode; every other role stays as the mode sets it (roles()).
 */
final class Mode
{
    public const SELFHOSTED = 'selfhosted';
    public const PRODUCTION = 'production';
    public const NAMES = [self::SELFHOSTED, self::PRODUCTION];

    /** @param array<string, mixed> $production battery.json modes.production */
    /** @param array<string, mixed> $production battery.json modes.production @param list<string> $parkedOn --parked-on */
    private function __construct(public readonly string $name, public readonly ?string $planner, private readonly array $production, public readonly array $parkedOn = []) {}

    /** The mode named, with its planner (null: the mode's own deciding model). @throws \InvalidArgumentException */
    public static function of(string $name, ?string $planner, Battery $battery, array $parkedOn = []): self
    {
        $parkedOn = array_values(array_unique(array_filter(array_map('trim', $parkedOn), 'strlen')));
        $known = \App\Lib\Harvester\Parked::switches();
        foreach ($parkedOn as $p) {
            if (!isset($known[$p])) { throw new \InvalidArgumentException("--parked-on names the switches of app/Config/parked.json: \"$p\" is none"); }
        }
        if (!in_array($name, self::NAMES, true)) { throw new \InvalidArgumentException('--mode is ' . implode(' or ', self::NAMES)); }
        if ($planner !== null) {
            $planner = trim($planner);
            if (!self::knownModel($planner)) {
                throw new \InvalidArgumentException("--planner names a Claude model the price table has (Llm\\ModelPrices): \"$planner\" is none");
            }
        }
        return new self($name, $planner, $battery->productionMode(), $parkedOn);
    }

    /** Today's battery: self-hosted, its own deciding model. */
    public static function selfhosted(): self
    {
        return new self(self::SELFHOSTED, null, []);
    }

    /** A Claude model the price table names: the deciding client asks Anthropic for it by name. */
    public static function knownModel(string $model): bool
    {
        return str_starts_with($model, 'claude-') && isset(ModelPrices::TABLE[$model]);
    }

    public function production(): bool
    {
        return $this->name === self::PRODUCTION;
    }

    /**
     * The deciding model the run's searches plan with: the planner given, else production's harvester.yml
     * engine.deciding_model, else (self-hosted) what this process's edition and environment give (DecidingModel::name()).
     */
    public function decidingModel(): string
    {
        if ($this->planner !== null) { return $this->planner; }
        if ($this->production()) { return DecidingModel::hosted() !== '' ? DecidingModel::hosted() : Models::strong(); }
        return DecidingModel::name();
    }

    /** @return list<string> the engine features production turns on (battery.json modes.production.features_on) */
    public function featuresOn(): array
    {
        return array_values(array_map('strval', (array) ($this->production['features_on'] ?? ['understand_first'])));
    }

    /**
     * Whether the run's searches read the request before they are planned (understand_first): production when its features
     * name it, self-hosted as this process's environment and the config make it (the workers inherit both).
     */
    public function readsRequest(): bool
    {
        return $this->production() ? in_array('understand_first', $this->featuresOn(), true) : Strictness::feature('understand_first');
    }

    /**
     * The environment the run's process and the searches' workers it spawns get, by variable: a value to set, null to unset.
     * Self-hosted: nothing but the planner's deciding model. Production: the hosted deciding model (or the planner), its
     * features on and no other switch, effort or engine forced (as production's environment file).
     *
     * @return array<string, ?string>
     */
    public function env(): array
    {
        $on = $this->parkedOn !== [] ? implode(',', $this->parkedOn) : null;
        if (!$this->production()) {
            return ($this->planner !== null ? [DecidingModel::ENV => $this->planner] : []) + ($on !== null ? [Parked::ENV => $on] : []);
        }
        return [
            DecidingModel::ENV => $this->decidingModel(),
            Strictness::FEATURES_ENV => implode(',', $this->featuresOn()), Strictness::FEATURES_OFF_ENV => null,
            Parked::ENV => $on, Parked::OFF_ENV => null, Strictness::ENV => null, Effort::ENV => null, EngineChoice::ENV => null,
        ];
    }

    /** Puts $env (env()) in this process's environment: the workers it spawns inherit it. @param array<string, ?string> $env */
    public static function apply(array $env): void
    {
        foreach ($env as $k => $v) { putenv($v === null ? $k : "$k=$v"); }
    }

    /**
     * Each role's model as this process's environment and config make them (after apply()): what a search asks, by role.
     * null: the role makes no call (request clarity off; the content check, which the web installs and the battery's
     * command-line searches never run).
     *
     * - source_plan, reconsideration: the deciding model (Engine\DecidingModel::client asks it by name);
     * - request_reading: the strong model, by name (Llm\RoleModels::forReading), while understand_first is on;
     * - setup_draft: the synthesizer and its entity repair name the strong model, answered by the AI client's configured
     *   model (the fast one) while the parked named_model is off, as in both editions (Llm\RoleModels::forSynthesizer);
     * - v1_planner_fallback: v1's planner after two source plans that failed their check, on the fast model;
     * - page_reading, judge, single_record, kind_check, source_sample, self_check: the fast model.
     *
     * @return array<string, ?string>
     */
    public static function roles(): array
    {
        $fast = Models::fast();
        $strong = Models::strong();
        $deciding = DecidingModel::name();
        return [
            'source_plan' => $deciding, 'reconsideration' => $deciding,
            'request_reading' => Strictness::feature('understand_first') ? $strong : null,
            'setup_draft' => Parked::on('named_model') ? $strong : $fast,
            'v1_planner_fallback' => $fast,
            'page_reading' => $fast, 'judge' => $fast, 'single_record' => $fast, 'kind_check' => $fast, 'source_sample' => $fast, 'self_check' => $fast,
            'content_check' => null,
        ];
    }

    /**
     * The limits a case's search runs with in this mode: its search limits (createFromPrompt's), a pass's AI cap (pass_usd)
     * and the AI the battery lets its passes spend in all before it stops the search (ai_room_usd; null: none but the caps).
     *
     * @param array<string, mixed> $case the case's limits (battery.json, its defaults filled)
     * @return array{max_rows: int, max_credits: int, max_passes: int, max_seconds: int, ask_credits?: int, pass_usd: float, ai_room_usd: ?float}
     */
    public function limits(array $case): array
    {
        if (!$this->production()) {
            return ['max_rows' => (int) $case['max_rows'], 'max_credits' => (int) $case['max_credits'], 'max_passes' => (int) $case['max_passes'],
                'max_seconds' => (int) $case['max_seconds'], 'pass_usd' => (float) $case['max_llm_usd'], 'ai_room_usd' => null];
        }
        $d = SearchState::defaultLimits();
        $credits = (int) $d['max_credits'];
        return ['max_rows' => (int) $case['max_rows'], 'max_credits' => $credits, 'max_passes' => (int) $d['max_passes'], 'max_seconds' => TimeLimit::DEFAULT_SECONDS,
            'ask_credits' => $credits, 'pass_usd' => self::creditsAsAi($credits), 'ai_room_usd' => $this->aiRoom()];
    }

    /** The AI a case's passes may spend in production mode before the battery stops its search (battery.json). */
    public function aiRoom(): float
    {
        return (float) ($this->production['case_ai_usd'] ?? 0.40);
    }

    /** What a pass may spend past the room before the battery's next read stops it (its worst; battery.json). */
    public function stopMargin(): float
    {
        return (float) ($this->production['stop_margin_usd'] ?? 0.10);
    }

    /** $credits as AI dollars at the engine's stand-in weight (engine thresholds action.ai_credits_per_usd, no account's price), to the cent. */
    public static function creditsAsAi(int $credits): float
    {
        return round($credits / (float) Thresholds::get('action.ai_credits_per_usd'), 2);
    }

    /**
     * What a run records of its mode (state.json, the scorecard): its name, planner, deciding model, the environment it set
     * and each role's model (roles(), read after apply()).
     *
     * @param ?array<string, ?string> $roles
     * @return array<string, mixed>
     */
    public function record(?array $roles = null): array
    {
        return ['name' => $this->name, 'planner' => $this->planner, 'deciding_model' => $this->decidingModel(), 'env' => $this->env(), 'roles' => $roles ?? self::roles(),
            'parked_on' => $this->parkedOn];
    }

    /** Why a run recorded as $recorded (state.json mode) may not go on in this mode, or null. @param ?array<string, mixed> $recorded */
    public function refusalToResume(?array $recorded): ?string
    {
        $was = ['name' => (string) ($recorded['name'] ?? self::SELFHOSTED), 'planner' => isset($recorded['planner']) ? (string) $recorded['planner'] : null,
            'parked_on' => array_values(array_map('strval', (array) ($recorded['parked_on'] ?? [])))];
        if ($was['name'] === $this->name && $was['planner'] === $this->planner && $was['parked_on'] === $this->parkedOn) { return null; }
        return sprintf('it ran with --mode=%s%s%s; go on with the same, or start a new run', $was['name'], $was['planner'] !== null ? " --planner={$was['planner']}" : '',
            $was['parked_on'] !== [] ? ' --parked-on=' . implode(',', $was['parked_on']) : '');
    }

    /** One line for the output and the scorecard. */
    public function line(): string
    {
        $what = $this->production()
            ? "production: the hosted models, " . implode(', ', $this->featuresOn()) . " on, production's default limits"
            : 'selfhosted: the self-hosted models, understand_first ' . ($this->readsRequest() ? 'on' : 'off') . ', each case\'s own caps';
        return "$what; deciding model " . $this->decidingModel() . ($this->planner !== null ? ' (--planner)' : '')
            . ($this->parkedOn !== [] ? '; switches on: ' . implode(', ', $this->parkedOn) . ' (--parked-on)' : '');
    }
}

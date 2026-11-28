<?php
namespace App\Lib\Harvester\Llm;

use App\Lib\Account\Edition;
use App\Lib\Harvester\HarvesterConfig;
use App\Lib\Settings\Routing;

/**
 * v1's models, as settings. fast(): the model of the calls made by the hundred (page reading, judging,
 * the row-kind net, a pass's self-check) and the AI client's configured model, which every structured
 * call that pins no model of its own asks whatever model it names (TaphraLlm): harvester.yml
 * reading.llm.model, with the reading on Anthropic. strong(): the model the drafting roles name (the
 * synthesizer, the evaluator, the request's reading, the cycle review): harvester.yml ai.strong_model.
 * FAST and STRONG are their defaults; release 59 ran on V59_FAST and V59_STRONG, which configured are
 * asked as they were (ModelRequest: their temperature, no effort). use() sets a process's own (a test
 * harness whose figures are sized for release 59's prices), over the file.
 *
 * A self-hosted process runs on the AI its install's routing names (Settings\Routing: the planner's and the reader's
 * connections and models), put in force where the process starts (SelfHostedBoot calls follow()): fast() is the reader's
 * model, strong() the planner's, under a process's own and over the file's, and asked() gives the model a call asks for one
 * it names (a Claude model on OpenAI or an OpenAI-compatible endpoint). setup() is that routing while it is in force; the
 * AI client and the page reading follow it too (TaphraLlm, HarvesterConfig::readingLlm). Hosted ignores it.
 */
final class Models
{
    /** The default fast model. */
    public const FAST = 'claude-haiku-5-5';

    /** The default strong model. */
    public const STRONG = 'claude-sonnet-5-5';

    /** Release 59's models (before 2026-11-20). */
    public const V59_FAST = 'claude-haiku-4-5-20251001';
    public const V59_STRONG = 'claude-sonnet-4-6';

    /** @var array{fast: string, strong: string}|null a process's own models (use()) */
    private static ?array $use = null;

    /** @var array{fast: string, strong: string}|null harvester.yml's, as read */
    private static ?array $file = null;

    /** The install's routing the process follows (follow()), in force only self-hosted (setup()). */
    private static ?Routing $setup = null;

    /**
     * The fast model: a process's own (use()), else the install's AI choice's (setup()), else harvester.yml's
     * reading.llm.model (FAST when the reading is not Anthropic's).
     */
    public static function fast(): string
    {
        return self::$use['fast'] ?? self::routed('reader') ?? self::file()['fast'];
    }

    /** The strong model: a process's own (use()), else the install's AI choice's (setup()), else harvester.yml's ai.strong_model. */
    public static function strong(): string
    {
        return self::$use['strong'] ?? self::routed('planner') ?? self::file()['strong'];
    }

    /** Follow the install's routing ($routing null: none). SelfHostedBoot calls it where a process starts. */
    public static function follow(?Routing $routing): void
    {
        self::$setup = $routing;
    }

    /** The install's routing in force: the one followed, on a self-hosted install; null when hosted or when none was. */
    public static function setup(): ?Routing
    {
        return self::$setup !== null && !Edition::isHosted() ? self::$setup : null;
    }

    /** The model of an AI role of the routing in force (planner, reader), null when none. */
    private static function routed(string $role): ?string
    {
        $m = $role === 'planner' ? self::setup()?->plannerModel() : self::setup()?->readerModel();
        return $m !== null && $m !== '' ? $m : null;
    }

    /**
     * The model a call that names $named asks: the install's routing's for it (Routing::modelFor), else $named. A process's
     * own models (use(): a test harness) are asked as named.
     */
    public static function asked(string $named): string
    {
        return self::$use === null ? (self::setup()?->modelFor($named) ?? $named) : $named;
    }

    /** The models a process uses over harvester.yml's ($fast null: the file's again). */
    public static function use(?string $fast, ?string $strong = null): void
    {
        self::$use = $fast !== null ? ['fast' => $fast, 'strong' => $strong ?? self::STRONG] : null;
        self::$file = null;
    }

    /** The models use() set, or null. @return array{fast: string, strong: string}|null */
    public static function pinned(): ?array
    {
        return self::$use;
    }

    /** The fast model $c configures (fast() of a process whose harvester.yml is $c): a process's own (use()), else its reading's. */
    public static function fastOf(HarvesterConfig $c): string
    {
        return self::$use['fast'] ?? self::routed('reader') ?? self::fastFrom($c->fileReadingLlm());
    }

    /** The reading LLM of a process: the install's AI choice in force (its provider and fast model), else $file's. @param array{provider: string, model: string, max_input_chars: int} $file @return array{provider: string, model: string, max_input_chars: int} */
    public static function readingOver(array $file): array
    {
        $s = self::$use === null ? self::setup() : null;
        $reader = $s?->attempts('reader')[0] ?? null;
        return $reader === null ? $file : ['provider' => $reader[0]->adapter, 'model' => $reader[1], 'routed' => true, 'label' => $reader[0]->label] + $file;
    }

    /** The reading LLM's model with the reading on Anthropic, else FAST. @param array{provider: string, model: string} $reading */
    private static function fastFrom(array $reading): string
    {
        return $reading['provider'] === 'anthropic' && trim($reading['model']) !== '' ? trim($reading['model']) : self::FAST;
    }

    /** @return array{fast: string, strong: string} */
    private static function file(): array
    {
        if (self::$file === null) {
            try {
                $c = HarvesterConfig::fromFile(dirname(__DIR__, 3) . '/Config/harvester.yml');
            } catch (\Throwable) {
                $c = HarvesterConfig::defaults();
            }
            self::$file = ['fast' => self::fastFrom($c->fileReadingLlm()), 'strong' => $c->strongModel()];
        }
        return self::$file;
    }
}

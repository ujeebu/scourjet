<?php
namespace App\Lib\Harvester\Money;

use App\Lib\Harvester\Knowledge\{ToolCatalog, UjeebuKnowledge};
use App\Lib\Harvester\Llm\ModelPrices;

/**
 * The worst a step can cost, reserved before it is made (SpendGuard): never a typed number, always
 * the data the app already prices with.
 *
 * - A page read (any Ujeebu request): the highest credit figure the tool catalog states for its
 *   endpoint across its variants (a scrape with JS on premium proxies, an extract with JS, a
 *   search...); a batch search at its price per 10 results times the results asked; a read with a
 *   recipe at the larger of that recipe's credits in the guides (else its site's price per page) and
 *   the endpoint's dearest request. Null when the
 *   catalog prices no such request, or prices it by the page of a job (a crawl): a request whose
 *   worst cannot be named is never made under a guard.
 * - An AI call: its input counted as characters / 3 (a deliberate over-count) at the model's
 *   dearest input-side rate (input, a 5-minute or a 1-hour cache write; the long-prompt card once
 *   the count passes its threshold), plus its whole output room (max_tokens) at the output rate,
 *   from ModelPrices. In US dollars; CreditRate turns them into credits.
 */
final class WorstCost
{
    /** UTF-8 bytes per input token counted for a worst cost: fewer than any tokenizer gives, so the count is over. */
    public const INPUT_CHARS_PER_TOKEN = 3;

    /** Credit figures of a catalog entry that are not one request's price. */
    private const NOT_A_REQUEST_PRICE = ['per_10_results', 'per_page', 'quote', 'usd_per_1000_calls'];

    /** @var array<string, self> per synced-knowledge directory */
    private static array $installed = [];

    public function __construct(private readonly ToolCatalog $tools, private readonly ?UjeebuKnowledge $knowledge = null) {}

    /** This install's catalog and guides (one per process and knowledge copy). */
    public static function installed(): self
    {
        $key = UjeebuKnowledge::defaultStorageDir();
        if (!isset(self::$installed[$key])) {
            $knowledge = UjeebuKnowledge::installed();
            self::$installed[$key] = new self(ToolCatalog::installed($knowledge), $knowledge);
        }
        return self::$installed[$key];
    }

    /** The worst credits of one request to $path (/serp, /scrape...) with $params; null when it cannot be named. @param array<string,mixed> $params */
    public function page(string $path, array $params): ?int
    {
        $blocks = $this->tools->endpointCredits($path);
        if ($blocks === []) { return null; }
        foreach ($blocks as $b) {
            if (isset($b['credits']['per_page'])) { return null; }   // billed by the page of a job, up to the job's own cap
        }
        $recipe = $params['recipe'] ?? null;
        if (is_string($recipe) && $recipe !== '') {
            // A read with a recipe: the larger of its price in the guides and the dearest request of its endpoint (the
            // recipe's own settings may render or go through premium proxies). A recipe the guides do not price: none.
            $price = $this->recipePrice($recipe, is_string($params['url'] ?? null) ? $params['url'] : '');
            return $price === null ? null : max($price, $this->endpointWorst($blocks) ?? 0);
        }
        if (self::on($params['batch'] ?? null)) {
            $per10 = null;
            foreach ($blocks as $b) {
                if (is_numeric($b['credits']['per_10_results'] ?? null)) { $per10 = max($per10 ?? 0.0, (float) $b['credits']['per_10_results']); }
            }
            if ($per10 === null) { return null; }
            $asked = is_numeric($params['results_count'] ?? null) ? max(1, (int) $params['results_count']) : 10;
            return (int) ceil($per10 * (int) ceil($asked / 10));
        }
        return $this->endpointWorst($blocks);
    }

    /** The highest request price the catalog states among an endpoint's entries. @param list<array{params: array<string,mixed>, credits: array<string,mixed>}> $blocks */
    private function endpointWorst(array $blocks): ?int
    {
        $worst = null;
        foreach ($blocks as $b) {
            foreach ($b['credits'] as $k => $v) {
                if (in_array((string) $k, self::NOT_A_REQUEST_PRICE, true) || !is_numeric($v)) { continue; }
                $worst = max($worst ?? 0.0, (float) $v);
            }
        }
        return $worst === null ? null : (int) ceil($worst);
    }

    /** The dearest single page read the catalog prices (a scrape with JS on premium proxies). */
    public function maxPageRead(): int
    {
        $max = 0;
        foreach ($this->tools->endpoints() as $e) {
            if (!str_starts_with($e, '/')) { continue; }
            $max = max($max, $this->page($e, []) ?? 0);
        }
        return $max;
    }

    /**
     * The input tokens a prompt is counted as for its worst cost: its UTF-8 bytes / 3, so a text in a script of several
     * bytes a character (Japanese, Chinese, Arabic) is never counted under what a tokenizer gives it.
     */
    public static function inputTokens(string $promptText): int
    {
        return (int) ceil(strlen($promptText) / self::INPUT_CHARS_PER_TOKEN);
    }

    /** The worst US dollars of one AI call: its counted input at the dearest input rate, and its whole output room. */
    public function ai(string $model, string $promptText, int $maxOutputTokens): float
    {
        return self::call($model, $promptText, $maxOutputTokens);
    }

    /** ai() without the catalog (an AI call's worst needs only the model's prices): what a pass's AI meter holds a call at. */
    public static function call(string $model, string $promptText, int $maxOutputTokens): float
    {
        return self::aiTokens($model, self::inputTokens($promptText), $maxOutputTokens);
    }

    /** The worst US dollars of a call of $inputTokens counted input and $maxOutputTokens of output room. */
    private static function aiTokens(string $model, int $inputTokens, int $maxOutputTokens): float
    {
        $r = ModelPrices::rates($model, $inputTokens);
        return ($inputTokens * max($r[0], $r[2], $r[3]) + max(0, $maxOutputTokens) * $r[1]) / 1_000_000;
    }

    /**
     * The worst US dollars of one page reading call, from the reader's own limits (harvester.yml reading.llm): its model,
     * a page chunk at its limit in characters written in a script of 3 UTF-8 bytes each, as much again in bytes for the
     * reader's instructions, the user's examples and the output schema, and its whole output room as the AI client asks it
     * of that model (TaphraLlm::roomOf: a current model's room is raised for its tokenizer, and for its thinking where it
     * may think, at the effort of the reading's calls), as a reading call reserves it. The smallest useful pass holds one,
     * so a pass approved at its minimum can read a page and extract it.
     */
    public function readingCall(?\App\Lib\Harvester\HarvesterConfig $config = null): float
    {
        $this->file ??= \App\Lib\Harvester\HarvesterConfig::fromFile(dirname(__DIR__, 3) . '/Config/harvester.yml');
        // The reading model as it is now (a process may set its own: Llm\Models::use), so the figure is never another model's.
        $reading = ($config ?? $this->file)->readingLlm();
        $chunk = max(0, (int) $reading['max_input_chars']);
        $model = (string) $reading['model'];
        $room = \App\Lib\Harvester\Llm\TaphraLlm::roomOf($model, 'extract', [], 'extract');
        return $this->readingCall[$model . '|' . $chunk . '|' . $room] ??= self::aiTokens($model, (int) ceil(($chunk * 3 + $chunk) / self::INPUT_CHARS_PER_TOKEN), $room);
    }

    /** This install's harvester.yml, once read. */
    private ?\App\Lib\Harvester\HarvesterConfig $file = null;

    /** @var array<string, float> reading calls' worst, by model, chunk and output room */
    private array $readingCall = [];

    /** A read with a recipe: its credits in the guides, else its site's price per page; null when neither is known. */
    private function recipePrice(string $name, string $url): ?int
    {
        $k = $this->knowledge ?? $this->tools->knowledge();
        $r = $k?->recipeNamed($name);
        if ($r !== null && $r->credits > 0) { return $r->credits; }
        $site = $url !== '' ? $k?->site($url) : ($r !== null ? $k?->site($r->domain) : null);
        $price = $site?->creditsPerPage;
        return $price !== null && $price > 0 ? (int) ceil($price) : null;
    }

    private static function on(mixed $v): bool
    {
        return $v === true || $v === 1 || (is_string($v) && in_array(strtolower($v), ['1', 'true', 'yes', 'on'], true));
    }
}

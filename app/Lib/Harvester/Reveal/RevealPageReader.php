<?php
namespace App\Lib\Harvester\Reveal;

use App\Lib\Harvester\CostMeter;
use App\Lib\Harvester\Read\{PageCache, PageCountry, PageReader};

/**
 * A page reader that reveals a page before reading it: the page is fetched through the reveal
 * driver (its hidden values clicked into view, the reveal's results carried in the page), then
 * read by the inner reader as it stands (hints `page_html`: no second fetch). The recipe of the
 * read is set before a round of reads (use()); the answer carries what the reveal did
 * (`reveal`: RevealResult::summary) and its credits, and counts as fetched.
 *
 * Reveals done since the last drain() are kept with their full log (a learned recipe repeats
 * the controls that changed the page).
 */
final class RevealPageReader implements PageReader
{
    /** The read mode a revealed page is saved under: this prefix, then sha1 of the driver, the recipe's config and the script. */
    public const CACHE_PREFIX = 'reveal:';
    /** The suffix of the mode a saved reveal's log is kept under. */
    public const LOG_SUFFIX = ':log';

    private ?RevealRecipe $recipe = null;
    private RevealOptions $options;
    /** @var list<RevealResult> */
    private array $done = [];
    /** @var list<array{url: string, result: RevealResult}> the reveals fetched (not read back from the cache) since the last drainFetched() */
    private array $fetched = [];
    /** @var list<string> the reveals that threw since the last drainErrors(), their messages */
    private array $errors = [];
    /** @var ?callable(string $url): float */
    private $price;
    private ?PageCache $cache = null;

    /**
     * @param ?CostMeter $meter where a reveal cut by the client timeout is recorded as possibly billed
     * @param ?callable(string $url): float $price what a reveal costs (the measured JS page price)
     */
    public function __construct(
        private readonly PageReader $inner,
        private readonly RevealDriver $driver,
        private readonly ?CostMeter $meter = null,
        ?callable $price = null,
    ) {
        $this->options = new RevealOptions();
        $this->price = $price;
    }

    /** The recipe the next reads reveal with (null: auto-detect the options' kinds). */
    public function use(?RevealRecipe $recipe, RevealOptions $options): void
    {
        $this->recipe = $recipe;
        $this->options = $options;
    }

    public function driver(): RevealDriver
    {
        return $this->driver;
    }

    public function read(string $url, array $schema, string $mode, array $hints = []): array
    {
        if (is_callable($hints['stop'] ?? null) && ($hints['stop'])()) {
            return ['stopped' => 'deadline', 'entries' => [], 'page_type' => null, 'via' => 'none', 'credits' => 0, 'next_url' => null, 'fetched' => false];
        }
        $settings = is_array($hints['settings'] ?? null) ? $hints['settings'] : [];
        // The country the page is read from when it needs one (Read\PageCountry): sent with the reveal, and part of its saved
        // copy's mode (a page that needs none keeps the mode it had).
        $settings = $this->country?->apply($url, $settings) ?? $settings;
        $options = new RevealOptions($this->options->kinds, $settings + $this->options->settings, $this->options->limits, $this->options->timeout);
        unset($hints['settings']);
        $key = self::cacheKey($this->driver->name(), $options->recipe($this->recipe)) . PageCountry::modeSuffix($this->country?->of($url));
        $saved = $this->cache?->get($url, $key);
        $log = $saved !== null ? $this->cache?->get($url, $key . self::LOG_SUFFIX) : null;
        $results = $log !== null ? json_decode($log['body'], true) : null;
        if ($saved !== null && is_array($results)) {
            // The same reveal of the page, saved with the log it left: read again at no cost.
            $r = self::fromSaved($saved['body'], $results, $this->driver->name());
            $this->done[] = $r;
            $out = $this->inner->read($url, $schema, $mode, ['page_html' => $r->html] + $hints);
            $out['fetched'] = false;
            $out['credits'] = 0;
            $out['reveal'] = $r->summary();
            return $out;
        }
        try {
            $r = $this->driver->reveal($url, $this->recipe, $options);
        } catch (\Throwable $e) {
            $this->errors[] = $e->getMessage();
            // The API may have run (and billed) a reveal the client stopped waiting for: it is
            // metered at the measured price, so the pass's spend does not undercount.
            if ($this->meter !== null && $this->price !== null && preg_match('/timed? ?out|timeout/i', $e->getMessage()) === 1) {
                $this->meter->record('reveal', 'scrape', (int) round(($this->price)($url)), 0.0);
            }
            throw $e;
        }
        $this->done[] = $r;
        $this->fetched[] = ['url' => $url, 'result' => $r];
        if ($r->left) {
            // A click left the page: what came back is another page, never read as the row's.
            return ['entries' => [], 'page_type' => null, 'via' => 'none', 'credits' => $r->credits, 'next_url' => null, 'html' => null,
                'fetched' => true, 'errors' => [], 'reveal' => $r->summary()];
        }
        // Only a reveal that ran to its end, clicked something and met no barrier is worth saving,
        // with the log it left (read back as saved, never parsed again from the page).
        if ($this->cache !== null && $r->complete && $r->barrier === null && $r->clicked() > 0) {
            $this->cache->put($url, $key, $r->html, $r->credits, 'reveal');
            $this->cache->put($url, $key . self::LOG_SUFFIX, (string) json_encode(['log' => $r->log, 'captured' => $r->captured,
                'possible_premium_relay' => $r->possiblePremiumRelay], JSON_HEX_TAG | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), 0, 'reveal');
        }
        $out = $this->inner->read($url, $schema, $mode, ['page_html' => $r->html] + $hints);
        $out['credits'] = (int) ($out['credits'] ?? 0) + $r->credits;
        $out['fetched'] = true;
        $out['reveal'] = $r->summary();
        return $out;
    }

    /** Save revealed pages there, and read a page's saved reveal instead of revealing it again (null: none). */
    public function useCache(?PageCache $cache): void
    {
        $this->cache = $cache;
    }

    /** The country each page is revealed from (Read\PageCountry; null: none is sent). */
    private ?PageCountry $country = null;

    public function useCountry(?PageCountry $country): void
    {
        $this->country = $country;
    }

    /**
     * The read mode a reveal is saved under: CACHE_PREFIX and the sha1 of the driver, the
     * recipe's config as canonical JSON (keys sorted, kinds included), and the reveal script
     * itself (a changed script reveals again). Its log is saved beside it under this mode and
     * LOG_SUFFIX.
     */
    public static function cacheKey(string $driver, RevealRecipe $recipe): string
    {
        static $script = null;
        $script ??= sha1((string) @file_get_contents(RevealScript::path()));
        $canonical = static function (mixed $v) use (&$canonical): mixed {
            if (!is_array($v)) {
                return $v;
            }
            if (!array_is_list($v)) {
                ksort($v);
            }
            return array_map($canonical, $v);
        };
        return self::CACHE_PREFIX . sha1($driver . "\n" . json_encode($canonical($recipe->scriptConfig())) . "\n" . $script);
    }

    /** A saved reveal as a result: its page and the log saved beside it. @param array<string,mixed> $saved */
    private static function fromSaved(string $html, array $saved, string $driver): RevealResult
    {
        return new RevealResult($html, array_values(array_filter((array) ($saved['log'] ?? []), 'is_array')),
            array_values(array_filter((array) ($saved['captured'] ?? []), 'is_array')), 0, 0.0, !empty($saved['possible_premium_relay']), null, true, $driver);
    }

    /** @return list<string> the messages of the reveals that threw since the last call */
    public function drainErrors(): array
    {
        $e = $this->errors;
        $this->errors = [];
        return $e;
    }

    /** @return list<array{url: string, result: RevealResult}> the reveals fetched since the last call, with their pages (saved reveals read again are not in it) */
    public function drainFetched(): array
    {
        $f = $this->fetched;
        $this->fetched = [];
        return $f;
    }

    /** @return list<RevealResult> the reveals done since the last drain */
    public function drain(): array
    {
        $done = $this->done;
        $this->done = [];
        return $done;
    }
}

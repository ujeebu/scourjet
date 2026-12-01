<?php
namespace App\Lib\Harvester\Provider;

use App\Lib\Harvester\CostMeter;
use App\Lib\Harvester\Http\{HttpResponse, HttpTransport};
use App\Lib\Harvester\Llm\SearchCall;
use App\Lib\Harvester\Read\{HtmlText, PageCache, PageCountry};

/**
 * A page API that reads pages for ScourJet with the person's own key (ScraperAPI, ScrapingBee, ZenRows, Zyte API,
 * Firecrawl, Bright Data): one request a read, kept with the run's recording (SearchCall::page: a read that failed or gave a
 * block page is kept, so a replay answers it the same way) and metered at the plan's price (ProviderPrice), by what the
 * provider says it billed. What a read asks for, in the options every page provider takes:
 *  - js: the page rendered in a browser. Without it, a provider that renders on demand reads the HTML as served, and a page
 *    with no text without its JavaScript is NeedsJavaScript: the role chain asks the JavaScript pages role, which renders it
 *    (FallbackScrapeProvider); a provider that renders every page (Firecrawl) reads it the same either way;
 *  - auto_proxy or premium_proxy (the escalation ladder's step up after a failed read: EscalatingScrapeProvider): the
 *    provider's stronger setting (its premium proxies, or its browser), billed at the provider's own higher rate;
 *  - proxy_country (Read\PageCountry): the country to read the page from, where the provider takes one with the request as
 *    sent; never a reason to send a dearer request.
 *
 * What it answers: the page's HTML; a refusal of the provider's own API as a ProviderError by kind (a refused key, an
 * invalid request, a rate limit, a server error, a time-out); the site's own answer in the words
 * EscalatingScrapeProvider::siteAnswer reads ("the site answered 404": final; "the site answered 403", "the site blocked
 * the read", a bot verification page served in place of the content: blocked, stepped up once). The key never appears in
 * a message: the provider's text is cut to 200 characters with the key taken out.
 */
abstract class PageApiProvider implements ScrapeProvider
{
    public function __construct(
        protected readonly HttpTransport $http,
        protected readonly CostMeter $meter,
        protected readonly string $instance,
        protected readonly string $apiKey,
        protected readonly ProviderPrice $price,
        protected readonly string $base,
    ) {}

    /** The provider's name in words, for its messages. */
    abstract protected function name(): string;

    /**
     * The request of one read: its method, its address, the parameters its recording is keyed by (never the key), its
     * headers, its body, and whether it renders the page in a browser.
     *
     * @return array{method: string, url: string, endpoint: string, params: array<string, mixed>, headers: array<string, string>, body: string, rendered: bool}
     */
    abstract protected function request(string $url, bool $js, bool $stronger, ?string $country): array;

    /** What the provider billed for $resp: its credits (CREDITS), or 1 for a billed call and 0 for an unbilled one (CALLS). */
    abstract protected function billed(HttpResponse $resp, bool $rendered, bool $stronger): int;

    /** The page's HTML in $resp, or the failure it names (a ProviderError, or the site's answer in siteAnswer's words). */
    abstract protected function page(HttpResponse $resp, string $url): string;

    final public function fetch(string $url, array $opts = []): string
    {
        // Never under a spend guard: its price is in dollars, not a worst in credits the guard can reserve.
        if (\App\Lib\Harvester\Money\ActiveSpendGuard::get() !== null) { throw \App\Lib\Harvester\Money\ActiveSpendGuard::refuse('no worst price in credits for ' . static::class); }
        $stronger = !empty($opts['premium_proxy']) || !empty($opts['auto_proxy']);
        $country = strtoupper(trim((string) ($opts[PageCountry::PARAM] ?? $opts['country'] ?? '')));
        $r = $this->request($url, !empty($opts['js']), $stronger, preg_match('/^[A-Z]{2}$/', $country) === 1 ? $country : null);
        $send = fn(): HttpResponse => $r['method'] === 'POST' ? $this->http->post($r['url'], $r['headers'], $r['body']) : $this->http->get($r['url'], $r['headers']);
        $resp = SearchCall::page(new SearchCall($this->instance, $r['method'], $r['endpoint'], $r['params'], $r['body']), $send);
        $this->meter->record($this->instance, 'scrape', 0, $this->price->usd($this->billed($resp, $r['rendered'], $stronger), $r['rendered']));
        $html = $this->page($resp, $url);
        $text = HtmlText::from($html);
        if (trim($text) === '') {
            // Read as served, it needs its JavaScript run: the JavaScript pages role renders it. Rendered, it is empty.
            if (!$r['rendered']) { throw new NeedsJavaScript('the page has no text without a browser (' . $this->name() . " read it without JavaScript): $url"); }
            return $html;
        }
        if (PageCache::looksBlocked($text)) {
            throw new \RuntimeException("the site served a bot verification page in place of the content: $url");
        }
        return $html;
    }

    /** The provider's own error text of $resp, its key taken out, one line, at most 200 characters. */
    protected function said(HttpResponse $resp): string
    {
        $j = $resp->json();
        $text = $resp->body;
        if (is_array($j)) {
            foreach (['detail', 'message', 'error', 'title'] as $k) {
                if (is_string($j[$k] ?? null) && trim($j[$k]) !== '') { $text = $j[$k]; break; }
            }
            if ($text === $resp->body && is_array($j['errors'] ?? null)) { $text = (string) json_encode($j['errors'], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE); }
        }
        return self::scrub($text, $this->apiKey);
    }

    /** $text without the key, one line, at most 200 characters. */
    public static function scrub(string $text, string $key): string
    {
        if (strlen($key) >= 6) { $text = str_replace($key, '[key]', $text); }
        return mb_substr(trim((string) preg_replace('/\s+/', ' ', $text)), 0, 200);
    }

    /** The provider's refusal of a read, by its HTTP status (ProviderError::ofStatus), in words that name the provider. */
    protected function refusal(HttpResponse $resp): ProviderError
    {
        return ProviderError::ofStatus($resp->status, $this->name() . ' returned HTTP ' . $resp->status . ': ' . $this->said($resp));
    }

    /** The site's own answer to the read, in the words EscalatingScrapeProvider::siteAnswer reads. */
    protected static function siteAnswered(int $status, string $url): \RuntimeException
    {
        return new \RuntimeException("the site answered {$status}: {$url}");
    }

    /** The site refused the read, as the provider reports it ($why: its words), in the words siteAnswer reads as a block. */
    protected function siteBlocked(string $why, string $url): \RuntimeException
    {
        return new \RuntimeException('the site blocked the read (' . $this->name() . ': ' . $why . "): {$url}");
    }
}

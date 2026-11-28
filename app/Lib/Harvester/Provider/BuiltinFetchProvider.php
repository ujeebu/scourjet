<?php
namespace App\Lib\Harvester\Provider;

use App\Lib\Harvester\CostMeter;
use App\Lib\Harvester\Http\{FetchRefused, HostPacer, HttpResponse, HttpTransport, PinnedFetchTransport, RobotsRules, WebAddress};
use App\Lib\Harvester\Read\{HtmlText, PageCache};

/**
 * The keyless page provider of the self-hosted edition (a `builtin` connection of the page reading role: Settings\Routing;
 * SCOURJET_BUILTIN_FETCHER=1 while a role names it): pages read with plain HTTP straight from this machine, at no cost. It
 * reads pages only, and runs no JavaScript: a page with no text without its JavaScript is NeedsJavaScript, which the role
 * chain hands to the JavaScript pages role (Ujeebu) when there is one; a site that blocks plain requests needs a provider
 * with proxies (Ujeebu, next in the page role). Search needs a provider of its own.
 *
 * Its rules, for each page and each redirect it follows (at most MAX_REDIRECTS):
 *  - an http or https address with a host (WebAddress), else refused;
 *  - the site's robots.txt is asked first and kept to (RobotsRules, for the ScourJet agent, else *): a page it disallows is
 *    never requested, and a site whose robots.txt cannot be read (a 5xx, a 429, a timeout) is not read for the rest of the
 *    pass;
 *  - at most one request to a site every MIN_INTERVAL seconds, its robots.txt's included (HostPacer);
 *  - its user agent says what it is (USER_AGENT), and asks for HTML;
 *  - at most MAX_PAGES pages a pass (it costs nothing, so no credit or dollar cap would stop it);
 *  - its transport (PinnedFetchTransport) refuses private networks, this server and cloud metadata addresses, pins each
 *    connection to the address it checked, and stops a page at its byte cap.
 *
 * What the site answered is a RuntimeException in the words EscalatingScrapeProvider::siteAnswer reads ("the site answered
 * 403"). Its own refusals are FetchRefused. It takes no provider option (js, proxies: it has none), so a step up of the
 * escalation ladder would send it the same request: a page it failed on in this pass is answered with that failure again,
 * never sent twice.
 */
final class BuiltinFetchProvider implements ScrapeProvider
{
    /** The catalog instance's opt-in variable: 1 turns the built-in fetcher on (Settings\ProviderSetup puts it there). */
    public const ENV_ON = 'SCOURJET_BUILTIN_FETCHER';
    /** Self-hosted: 1 lets the fetcher read private addresses (the install's own network) and other ports. */
    public const ENV_PRIVATE = 'SCOURJET_FETCH_PRIVATE';

    public const USER_AGENT = 'Mozilla/5.0 (compatible; ScourJet/1.1; +https://github.com/ujeebu/scourjet)';
    public const MAX_REDIRECTS = 5;
    /** Seconds between two requests to one site. */
    public const MIN_INTERVAL = 2.0;
    /** The most pages one pass reads with it: free, so no credit or dollar cap holds it, this does. */
    public const MAX_PAGES = 1000;
    /** The pages this pass read with it. */
    private int $pages = 0;
    /** The most failures remembered in a pass (a page failed on is answered from here). */
    private const REMEMBERED = 500;

    private const HEADERS = ['User-Agent' => self::USER_AGENT, 'Accept' => 'text/html,application/xhtml+xml;q=0.9,*/*;q=0.8'];

    /** Test seam: the transport every fetcher of a pass uses (null: the pinned one to the sites). */
    private static ?HttpTransport $transport = null;

    /** Tests: the fetchers forPass builds read the sites through $t (null: the real way again). */
    public static function useTransport(?HttpTransport $t): void
    {
        self::$transport = $t;
    }

    /** @var array<string, \RuntimeException> the pages failed on in this pass, by address */
    private array $failed = [];

    /**
     * @param HttpTransport $http the pages' transport (forPass: pinned, each request taking its site's turn)
     * @param RobotsRules $robots robots.txt, read through a transport paced with the pages'
     */
    public function __construct(
        private readonly HttpTransport $http,
        private readonly CostMeter $meter,
        private readonly string $instance,
        private readonly RobotsRules $robots,
    ) {}

    /**
     * The fetcher of a pass: its pages and robots.txt files through the pinned transport ($env's SCOURJET_FETCH_PRIVATE 1:
     * private addresses allowed, self-hosted only), both paced by one HostPacer, robots.txt with its own timeout and byte
     * cap. @param array<string,string> $env
     */
    public static function forPass(array $env, CostMeter $meter, string $instance, ?HostPacer $pacer = null): self
    {
        if (self::$transport !== null) {
            // Tests: the sites a fake (its pages and robots.txt), unpaced.
            return new self(self::$transport, $meter, $instance, new RobotsRules(self::$transport, ['User-Agent' => self::USER_AGENT]));
        }
        $private = (string) ($env[self::ENV_PRIVATE] ?? '') === '1';
        $pacer ??= new HostPacer(self::MIN_INTERVAL);
        return new self($pacer->pacing(new PinnedFetchTransport(allowPrivate: $private)), $meter, $instance,
            new RobotsRules($pacer->pacing(new PinnedFetchTransport(RobotsRules::TIMEOUT, 10, RobotsRules::MAX_BYTES, $private)), ['User-Agent' => self::USER_AGENT]));
    }

    public function fetch(string $url, array $opts = []): string
    {
        if (isset($this->failed[$url])) { throw $this->failed[$url]; }
        if ($this->pages >= self::MAX_PAGES) { throw new FetchRefused('this pass read ' . self::MAX_PAGES . ' pages with the built-in fetcher, its most: ' . $url); }
        $this->pages++;
        try {
            return $this->follow($url);
        } catch (\RuntimeException $e) {
            if (count($this->failed) >= self::REMEMBERED) { array_shift($this->failed); }
            $this->failed[$url] = $e;
            throw $e;
        }
    }

    /** The page at $url, through its redirects, each address admitted before it is asked. */
    private function follow(string $url): string
    {
        $at = $url;
        for ($hop = 0; ; $hop++) {
            $this->admit($at);
            if ($hop === 0) { $this->meter->record($this->instance, 'scrape', 0, 0.0); }   // one call a page, its redirects included
            $resp = $this->http->get($at, self::HEADERS);
            $to = $resp->redirectTo($at);
            if ($to === null) { return $this->content($at, $resp); }
            if ($hop >= self::MAX_REDIRECTS) { throw new FetchRefused('the page redirects more than ' . self::MAX_REDIRECTS . " times: $url"); }
            $at = $to;
        }
    }

    /** Refuses an address that is not http or https with a host, or that its site's robots.txt disallows. */
    private function admit(string $url): void
    {
        if (WebAddress::host($url) === null) {
            throw new FetchRefused(WebAddress::writtenHost($url) === null ? "only http and https addresses are fetched: $url" : "the site's address could not be read: $url");
        }
        if (!$this->robots->allows($url)) {
            throw new FetchRefused("robots.txt disallows $url");
        }
    }

    /** The body of a final answer, or the failure that names what the site answered. */
    private function content(string $url, HttpResponse $resp): string
    {
        if (!$resp->ok()) {
            throw new \RuntimeException("the site answered {$resp->status}: $url");
        }
        $text = HtmlText::from($resp->body);
        if (trim($text) === '') {
            throw new NeedsJavaScript("the page has no text without a browser (the built-in fetcher runs no JavaScript): $url");
        }
        if (PageCache::looksBlocked($text)) {
            throw new \RuntimeException("the site served a bot verification page in place of the content: $url");
        }
        return $resp->body;
    }
}

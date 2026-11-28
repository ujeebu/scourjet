<?php
namespace App\Lib\Harvester\Reveal;

use App\Lib\Harvester\Frontier\Frontier;
use App\Lib\Harvester\Knowledge\HostKnowledge;

/**
 * The default reveal (reveal.driver custom_js_await): the reveal script awaited
 * (CustomJsAwaitRevealDriver), with the scroll wait (CustomJsScrollRevealDriver) as its fallback.
 *
 * The awaiting is measured, not promised: a scrape that ran custom_js as a classic script would
 * refuse the await and give the page back as the site served it, with no marker of the reveal at
 * all. Such an answer is told from a page a click left by the page itself (samePage: its declared
 * address, else its own path, is the one asked for, and it holds its own text); the page is then
 * revealed once more with the scroll wait, and the host is kept as one where await does not work
 * (HostKnowledge::noteRevealAwaitFailed, Frontier::DROP_TTL: 30 days), so its next pages are
 * revealed with the scroll wait at once. A page a click left is never retried: it is not the
 * row's page.
 *
 * The result is the one that revealed the page (its driver says which), with every call's
 * credits and seconds.
 */
final class AwaitFallbackRevealDriver implements RevealDriver
{
    /** The fewest characters of its own text a page holds to be taken for itself (an error page is not). */
    public const MIN_TEXT = 200;

    /** @var array<string, true> the hosts this driver found await not working on, by bare host */
    private array $noAwait = [];

    public function __construct(
        private readonly RevealDriver $await,
        private readonly RevealDriver $scroll,
        private readonly ?HostKnowledge $hosts = null,
        private readonly int $maxAge = Frontier::DROP_TTL,
    ) {}

    public function name(): string
    {
        return 'custom_js_await';
    }

    public function reveal(string $url, ?RevealRecipe $recipe, RevealOptions $options): RevealResult
    {
        $host = self::bare((string) parse_url($url, PHP_URL_HOST));
        if (isset($this->noAwait[$host]) || ($host !== '' && $this->hosts?->revealAwaitFailed($host, $this->maxAge))) {
            return $this->scroll->reveal($url, $recipe, $options);
        }
        $r = $this->await->reveal($url, $recipe, $options);
        if (!$r->left || !self::samePage($url, $r->html)) {
            return $r;
        }
        $this->noAwait[$host] = true;
        if ($host !== '') {
            $this->hosts?->noteRevealAwaitFailed($host);
        }
        error_log("SJ reveal: {$host} gave the page back without the awaited script having run; revealed again with the scroll wait (and so for 30 days)");
        return $this->scroll->reveal($url, $recipe, $options)->after($r->credits, $r->seconds);
    }

    /**
     * True when $html is the page $url names, as the site serves it: its own text there (at least
     * MIN_TEXT characters), and its declared address (canonical link, else og:url) the same host
     * and path (www, a trailing slash, the query and the encoding aside), or, declaring none, its
     * own path linked or written in it.
     */
    public static function samePage(string $url, string $html): bool
    {
        $body = preg_replace('#<(script|style|noscript|template|head)\b[^>]*>.*?</\1>#is', ' ', $html) ?? $html;
        $text = trim(preg_replace('/\s+/u', ' ', html_entity_decode(strip_tags($body), ENT_QUOTES | ENT_HTML5, 'UTF-8')) ?? '');
        if (mb_strlen($text) < self::MIN_TEXT) {
            return false;
        }
        $declared = null;
        if (preg_match('#<link\b(?=[^>]*\brel\s*=\s*["\']?canonical\b)[^>]*\bhref\s*=\s*["\']([^"\']+)#i', $html, $m)
            || preg_match('#<meta\b(?=[^>]*\bproperty\s*=\s*["\']og:url["\'])[^>]*\bcontent\s*=\s*["\']([^"\']+)#i', $html, $m)) {
            $declared = html_entity_decode($m[1], ENT_QUOTES | ENT_HTML5, 'UTF-8');
        }
        if ($declared !== null) {
            return self::key($declared, $url) === self::key($url, $url);
        }
        $path = (string) parse_url($url, PHP_URL_PATH);
        if (trim($path, '/') === '') {
            return stripos($html, (string) parse_url($url, PHP_URL_HOST)) !== false;
        }
        $path = rtrim($path, '/');
        return str_contains($html, $path) || str_contains($html, rawurldecode($path)) || str_contains($html, self::encoded(rawurldecode($path)));
    }

    /** Host and path of $address (relative to $base), compared as one: bare host, decoded path, no trailing slash, lower case. */
    private static function key(string $address, string $base): string
    {
        $p = parse_url($address);
        if (!is_array($p)) {
            return '';
        }
        $host = self::bare((string) ($p['host'] ?? parse_url($base, PHP_URL_HOST)));
        return $host . '/' . mb_strtolower(trim(rawurldecode((string) ($p['path'] ?? '')), '/'));
    }

    /** A decoded path with its non-ASCII characters percent-encoded, as a page may link it. */
    private static function encoded(string $path): string
    {
        return (string) preg_replace_callback('/[^\x21-\x7e]+/', static fn(array $m): string => rawurlencode($m[0]), $path);
    }

    private static function bare(string $host): string
    {
        $host = strtolower(trim($host));
        return str_starts_with($host, 'www.') ? substr($host, 4) : $host;
    }
}

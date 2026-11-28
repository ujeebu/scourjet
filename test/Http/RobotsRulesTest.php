<?php
namespace App\Test\Http;

use App\Lib\Harvester\Http\ArrayHttpTransport;
use App\Lib\Harvester\Http\HttpResponse;
use App\Lib\Harvester\Http\HttpTransport;
use App\Lib\Harvester\Http\RobotsRules;
use PHPUnit\Framework\TestCase;

final class RobotsRulesTest extends TestCase
{
    private string|false $loggedTo = false;

    protected function setUp(): void
    {
        $this->loggedTo = ini_set('error_log', '/dev/null');   // the expected "not read" lines stay out of the output
    }

    protected function tearDown(): void
    {
        ini_set('error_log', (string) $this->loggedTo);
    }

    public function test_the_longest_match_wins_and_allow_wins_a_tie(): void
    {
        $r = RobotsRules::rules("User-agent: *\nDisallow: /shops/\nAllow: /shops/open\n", 'ScourJet');
        $this->assertSame([false, true, true], [RobotsRules::decide($r, '/shops/x'), RobotsRules::decide($r, '/shops/open-late'), RobotsRules::decide($r, '/about')]);
        $tie = RobotsRules::rules("User-agent: *\nDisallow: /a\nAllow: /a\n", 'ScourJet');
        $this->assertTrue(RobotsRules::decide($tie, '/a/b'));
    }

    public function test_our_own_group_beats_the_star_group(): void
    {
        $r = RobotsRules::rules("User-agent: scourjet\nDisallow: /\n\nUser-agent: *\nAllow: /", 'ScourJet');
        $this->assertFalse(RobotsRules::decide($r, '/a'));
        $versioned = RobotsRules::rules("User-agent: *\nDisallow: /\n\nUser-agent: ScourJet/1.0\nAllow: /\n", 'ScourJet');
        $this->assertTrue(RobotsRules::decide($versioned, '/a'), 'the product token is read before its version');
        $other = RobotsRules::rules("User-agent: ScourJetBot\nDisallow: /\n", 'ScourJet');
        $this->assertTrue(RobotsRules::decide($other, '/a'), 'another agent name is not ours');
    }

    public function test_wildcards_and_end_anchor(): void
    {
        $r = RobotsRules::rules("User-agent: *\nDisallow: /*.pdf$\nDisallow: /tmp*/cache\n", 'ScourJet');
        $this->assertFalse(RobotsRules::decide($r, '/a/b.pdf'));
        $this->assertTrue(RobotsRules::decide($r, '/a/b.pdf?x=1'));
        $this->assertFalse(RobotsRules::decide($r, '/tmp-1/x/cache/y'));
        $this->assertTrue(RobotsRules::decide($r, '/x/tmp/cache'));
        $anchored = RobotsRules::rules("User-agent: *\nDisallow: /$\n", 'ScourJet');
        $this->assertSame([false, true], [RobotsRules::decide($anchored, '/'), RobotsRules::decide($anchored, '/page')]);
    }

    public function test_groups_combine_and_an_empty_disallow_allows_all(): void
    {
        $txt = "# a comment\nDisallow: /zone\nUser-agent: other\nUser-agent: scourjet  # ours too\nDisallow: /a\n"
            . "Sitemap: https://a.test/sitemap.xml\nUser-agent: *\nDisallow: /\nuser-agent: ScourJet\ndisallow: /b\n";
        $r = RobotsRules::rules($txt, 'ScourJet');
        $this->assertSame([false, false, true, true], [RobotsRules::decide($r, '/a'), RobotsRules::decide($r, '/b/c'), RobotsRules::decide($r, '/c'), RobotsRules::decide($r, '/zone')]);
        $empty = RobotsRules::rules("User-agent: *\nDisallow:\n", 'ScourJet');
        $this->assertSame([], $empty);
        $this->assertTrue(RobotsRules::decide($empty, '/anything'));
        $this->assertTrue(RobotsRules::decide(RobotsRules::rules('', 'ScourJet'), '/x'), 'no rules: all allowed');
        $this->assertFalse(RobotsRules::decide(RobotsRules::rules("\xEF\xBB\xBFUser-agent: *\r\nDisallow: /x\r\n", 'ScourJet'), '/x'), 'a byte order mark and CRLF lines');
    }

    public function test_other_records_do_not_end_a_groups_user_agent_lines(): void
    {
        $r = RobotsRules::rules("User-agent: ScourJet\nCrawl-delay: 5\nUser-agent: other\nDisallow: /\n\nUser-agent: *\nAllow: /\n", 'ScourJet');
        $this->assertFalse(RobotsRules::decide($r, '/x'), 'RFC 9309 2.2.4: Crawl-delay does not end the group');
        $s = RobotsRules::rules("User-agent: ScourJet\nSitemap: https://a.test/s.xml\nUnknown-field: x\nDisallow: /a\nUser-agent: *\nDisallow: /\n", 'ScourJet');
        $this->assertSame([false, true], [RobotsRules::decide($s, '/a'), RobotsRules::decide($s, '/b')]);
    }

    public function test_an_address_with_no_http_or_https_host_is_never_allowed(): void
    {
        $t = new ArrayHttpTransport();
        $r = new RobotsRules($t);
        foreach (['http:/127.0.0.1:9/x', 'https:///x', 'ftp://a.test/x', '/relative', '', "https://a\u{FFFD}b.test/x"] as $url) {
            $this->assertFalse($r->allows($url), $url);
        }
        $this->assertSame([], $t->requested);
        $oneSlash = (new ArrayHttpTransport())->on('a.test/robots.txt', new HttpResponse(301, '', ['Location' => 'http:/127.0.0.1:9/robots.txt']));
        $this->assertFalse((new RobotsRules($oneSlash))->allows('https://a.test/x'), 'a redirect to one is not followed');
        $this->assertSame(['https://a.test/robots.txt'], $oneSlash->requested);
    }

    public function test_percent_encoding_is_compared_as_one_form(): void
    {
        $r = RobotsRules::rules("User-agent: *\nDisallow: /caf%C3%A9\nDisallow: /%7Euser\nDisallow: /straße\n", 'ScourJet');
        $this->assertFalse(RobotsRules::decide($r, '/caf%c3%a9/menu'));
        $this->assertFalse(RobotsRules::decide($r, '/~user/x'));
        $this->assertFalse(RobotsRules::decide($r, '/stra%C3%9Fe'));
        $this->assertTrue(RobotsRules::decide($r, '/cafe'));
    }

    public function test_a_robots_file_that_fails_blocks_the_host_once_and_is_not_asked_again(): void
    {
        $t = (new ArrayHttpTransport())->on('/robots.txt', new HttpResponse(503, ''));
        $r = new RobotsRules($t);
        $this->assertSame([false, false], [$r->allows('https://a.test/x'), $r->allows('https://a.test/y')]);
        $this->assertCount(1, $t->requested);
    }

    public function test_a_robots_file_that_cannot_be_reached_or_asks_to_slow_down_blocks_the_host(): void
    {
        $down = new class implements HttpTransport {
            public int $calls = 0;
            public function get(string $url, array $headers = []): HttpResponse { $this->calls++; throw new \RuntimeException("HTTP GET failed for $url: Operation timed out after 10001 milliseconds"); }
            public function post(string $url, array $headers = [], string $body = ''): HttpResponse { return $this->get($url, $headers); }
        };
        $r = new RobotsRules($down);
        $this->assertSame([false, false], [$r->allows('https://a.test/x'), $r->allows('https://a.test/z')]);
        $this->assertSame(1, $down->calls);
        $busy = new RobotsRules((new ArrayHttpTransport())->on('/robots.txt', new HttpResponse(429, '')));
        $this->assertFalse($busy->allows('https://a.test/x'), 'a site asking to slow down is read as unreachable, not as missing');
    }

    public function test_a_missing_robots_file_allows_all(): void
    {
        $t = (new ArrayHttpTransport())->on('a.test/robots.txt', new HttpResponse(404, 'not here'));
        $r = new RobotsRules($t);
        $this->assertSame([true, true], [$r->allows('https://a.test/private/x'), $r->allows('https://a.test/y')]);
        $this->assertSame(['https://a.test/robots.txt'], $t->requested);
    }

    public function test_one_robots_file_per_scheme_host_and_port(): void
    {
        $t = (new ArrayHttpTransport())
            ->on('https://a.test/robots.txt', new HttpResponse(200, "User-agent: *\nDisallow: /x"))
            ->on('http://a.test/robots.txt', new HttpResponse(404, ''))
            ->on('https://a.test:8443/robots.txt', new HttpResponse(200, "User-agent: *\nDisallow: /"));
        $r = new RobotsRules($t, ['User-Agent' => 'test-agent']);
        $this->assertSame([false, true, false, true], [$r->allows('https://a.test/x'), $r->allows('http://a.test/x'), $r->allows('https://a.test:8443/y'), $r->allows('https://A.test/y?x=1')]);
        $this->assertSame(['https://a.test/robots.txt', 'http://a.test/robots.txt', 'https://a.test:8443/robots.txt'], $t->requested);
        $this->assertTrue($r->allows('https://a.test:8443/robots.txt'), 'robots.txt itself is always allowed');
        $this->assertFalse($r->allows('https://a.test:443/x'), 'the default port is the same origin');
        $this->assertCount(3, $t->requested);
    }

    public function test_an_oversized_robots_file_is_read_up_to_the_cap(): void
    {
        $head = "User-agent: *\nDisallow: /private\n";
        $pad = str_repeat("# padding to push the next rule past the cap\n", (int) ceil((600000 - strlen($head)) / 46));
        $txt = $head . $pad . "Disallow: /late\n";
        $this->assertGreaterThan(RobotsRules::MAX_BYTES, strpos($txt, 'Disallow: /late'));
        $r = new RobotsRules((new ArrayHttpTransport())->on('/robots.txt', new HttpResponse(200, $txt)));
        $this->assertTrue($r->allows('https://a.test/late'));
        $this->assertFalse($r->allows('https://a.test/private'));
    }

    public function test_a_line_cut_by_the_cap_is_not_read(): void
    {
        $txt = "User-agent: *\n" . str_repeat('#', RobotsRules::MAX_BYTES - 30) . "\nDisallow: /private-area-of-the-site\n";
        $r = new RobotsRules((new ArrayHttpTransport())->on('/robots.txt', new HttpResponse(200, $txt)));
        $this->assertTrue($r->allows('https://a.test/private'), 'the cut line "Disallow: /priv" must not refuse more than the site wrote');
    }

    public function test_a_redirected_robots_file_is_followed_and_each_target_checked(): void
    {
        $t = (new ArrayHttpTransport())
            ->on('https://www.a.test/robots.txt', new HttpResponse(301, '', ['Location' => 'https://a.test/robots.txt']))
            ->on('https://a.test/robots.txt', new HttpResponse(200, "User-agent: *\nDisallow: /x"));
        $r = new RobotsRules($t);
        $this->assertSame([false, true], [$r->allows('https://www.a.test/x'), $r->allows('https://www.a.test/y')]);
        $this->assertSame(['https://www.a.test/robots.txt', 'https://a.test/robots.txt'], $t->requested);

        $asked = [];
        $private = (new ArrayHttpTransport())->on('b.test/robots.txt', new HttpResponse(302, '', ['Location' => 'http://10.0.0.7/robots.txt']));
        $refusing = new RobotsRules($private);
        $this->assertFalse($refusing->allows('https://b.test/x', static function (string $url) use (&$asked): bool { $asked[] = $url; return false; }));
        $this->assertSame(['http://10.0.0.7/robots.txt'], $asked, 'the target is checked before it is asked');
        $this->assertSame(['https://b.test/robots.txt'], $private->requested);

        $loop = new ArrayHttpTransport();
        for ($i = 0; $i < 7; $i++) { $loop->on('c.test/robots', new HttpResponse(302, '', ['Location' => "/robots$i.txt"])); }
        $this->assertFalse((new RobotsRules($loop))->allows('https://c.test/x'), 'past the redirects it follows, the host is not read');
        $this->assertCount(RobotsRules::MAX_REDIRECTS + 1, $loop->requested);

        $ftp = (new ArrayHttpTransport())->on('d.test/robots.txt', new HttpResponse(301, '', ['Location' => 'ftp://d.test/robots.txt']));
        $this->assertFalse((new RobotsRules($ftp))->allows('https://d.test/x'));
    }

    public function test_the_headers_given_are_sent_with_the_robots_request(): void
    {
        $t = new class implements HttpTransport {
            /** @var list<array<string,string>> */
            public array $headers = [];
            public function get(string $url, array $headers = []): HttpResponse { $this->headers[] = $headers; return new HttpResponse(404, ''); }
            public function post(string $url, array $headers = [], string $body = ''): HttpResponse { return $this->get($url, $headers); }
        };
        (new RobotsRules($t, ['User-Agent' => 'Mozilla/5.0 (compatible; ScourJet/1.0)']))->allows('https://a.test/');
        $this->assertSame([['User-Agent' => 'Mozilla/5.0 (compatible; ScourJet/1.0)']], $t->headers);
        $this->assertSame('ScourJet', RobotsRules::AGENT);
        $this->assertSame(512000, RobotsRules::MAX_BYTES);
    }
}

<?php
namespace Test\Net;

use App\Lib\Account\Edition;
use App\Lib\Net\{NetworkRefused, NoNetwork, OutboundUrl};
use App\Test\Support\TestDir;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The guard on an address a person types that the server then calls (the notification webhook): only http(s) on a
 * standard port, no name or password, a plain host; every address the name resolves to public (IPv4 and IPv6) and none
 * the server's own; checked again at the call, which is pinned to the addresses just checked, so a name that changes
 * its answer between the check and the call (DNS rebinding) reaches nothing else. Hosts resolve through a stand-in
 * here; the system's resolver is never asked in a test (NoNetwork).
 */
final class OutboundUrlTest extends TestCase
{
    /** @var array<string, list<list<string>>> host => the answers it gives, one per lookup (the last one repeats) */
    private array $dns = [];
    /** @var array<string, int> */
    private array $asked = [];

    protected function setUp(): void
    {
        $this->dns = ['hooks.example.com' => [['93.184.215.14']], 'v6.example.com' => [['2606:2800:21f:cb07:6820:80da:af6b:8b2c']],
            'both.example.com' => [['93.184.215.14', '2606:2800:21f:cb07:6820:80da:af6b:8b2c']]];
        $this->asked = [];
        OutboundUrl::resolveWith(function (string $host): array {
            $this->asked[$host] = ($this->asked[$host] ?? 0) + 1;
            $answers = $this->dns[$host] ?? [[]];
            return $answers[min($this->asked[$host], count($answers)) - 1];
        });
        OutboundUrl::ownAddresses(['127.0.0.1', '::1', '203.0.113.200', '5.75.10.20', '2a01:4f8:c0c:1234::1']);
    }

    protected function tearDown(): void
    {
        OutboundUrl::resolveWith(null);
        OutboundUrl::ownAddresses(null);
        foreach (['SCOURJET_EDITION', 'SCOURJET_PUBLIC_URL', OutboundUrl::PRIVATE_OK_ENV] as $k) { putenv($k); }
        Edition::setConfig(null);
    }

    public function test_a_public_https_or_http_address_on_a_standard_port_may_be_called(): void
    {
        foreach (['https://hooks.example.com/services/T0/B0/abc', 'http://hooks.example.com/hook', 'https://hooks.example.com:443/x',
                     'http://hooks.example.com:80/x', 'HTTPS://Hooks.Example.COM./x?y=1#z', 'https://v6.example.com/', 'https://both.example.com/'] as $url) {
            $this->assertNull(OutboundUrl::refusal($url), $url);
        }
        foreach (['https://93.184.215.14/hook', 'https://[2606:2800:21f:cb07:6820:80da:af6b:8b2c]/hook', 'http://1.1.1.1/'] as $url) {
            $this->assertNull(OutboundUrl::refusal($url), $url . ': a public address written as such');
        }
        $c = OutboundUrl::inspect('https://both.example.com/x');
        $this->assertSame(['why' => null, 'host' => 'both.example.com', 'port' => 443, 'addresses' => ['93.184.215.14', '2606:2800:21f:cb07:6820:80da:af6b:8b2c']], $c);
        $this->assertSame([], OutboundUrl::inspect('https://93.184.215.14/')['addresses'], 'an address written as such is not looked up');
    }

    public function test_only_http_and_https_on_standard_ports_with_no_name_or_password(): void
    {
        foreach (['ftp://hooks.example.com/x', 'file:///etc/passwd', 'gopher://hooks.example.com/', 'javascript:alert(1)', 'dict://hooks.example.com:11211/',
                     'ws://hooks.example.com/', 'ldap://hooks.example.com/'] as $url) {
            $this->assertSame(OutboundUrl::SCHEME, OutboundUrl::refusal($url), $url);
        }
        foreach (['https://hooks.example.com:8443/x', 'http://hooks.example.com:8080/', 'https://hooks.example.com:22/', 'http://hooks.example.com:6379/',
                     'http://93.184.215.14:8080/'] as $url) {
            $this->assertSame(OutboundUrl::PORT, OutboundUrl::refusal($url), $url);
        }
        $this->assertSame(OutboundUrl::PRIVATE, OutboundUrl::refusal('http://127.0.0.1:8097/v1/embed'), 'where it points says more than its port');
        $this->assertSame(OutboundUrl::INVALID, OutboundUrl::refusal('https://hooks.example.com:0/'));
        foreach (['https://user:pass@hooks.example.com/', 'https://user@hooks.example.com/', 'http://hooks.example.com@127.0.0.1/'] as $url) {
            $this->assertSame(OutboundUrl::USERINFO, OutboundUrl::refusal($url), $url);
        }
        foreach (['', 'not a url', 'hooks.example.com/x', '//hooks.example.com/x', "https://hooks.example.com/\nx", 'https://hooks example.com/',
                     'http://127.0.0.1:80\\@hooks.example.com/', 'https:///x', 'https://exa_mple-.com/', 'https://[::1/', 'https://[fe80::1%25eth0]/',
                     'https://' . str_repeat('a', 2050) . '.com/', "https://h\u{00e9}llo.example.com/"] as $url) {
            $this->assertSame(OutboundUrl::INVALID, OutboundUrl::refusal($url), json_encode($url));
        }
    }

    /** @return iterable<string, array{0: string}> */
    public static function privateAddresses(): iterable
    {
        foreach (['127.0.0.1', '127.8.9.10', '10.0.0.5', '10.255.255.255', '172.16.0.1', '172.31.255.254', '192.168.1.10', '169.254.169.254',
                     '169.254.0.1', '100.64.0.1', '100.100.100.200', '0.0.0.0', '0.1.2.3', '192.0.0.192', '192.0.2.10', '198.18.0.1', '198.19.255.1',
                     '198.51.100.7', '203.0.113.9', '224.0.0.1', '239.255.255.250', '240.0.0.1', '255.255.255.255', '192.88.99.1'] as $ip) {
            yield 'IPv4 ' . $ip => [$ip];
        }
        foreach (['::1', '::', '::ffff:127.0.0.1', '::ffff:10.0.0.1', '::ffff:93.184.215.14', '::127.0.0.1', '64:ff9b::a00:1', '64:ff9b:1::1',
                     '100::1', 'fc00::1', 'fd00:ec2::254', 'fd12:3456::1', 'fe80::1', 'febf::1', 'fec0::1', 'ff02::1', 'ff05::1:3',
                     '2001:db8::1', '2001::1', '2001:10::1', '2001:20::1', '2002:7f00:1::1', '2002:c0a8:101::1', '3fff::1', '1::1', '4000::1'] as $ip) {
            yield 'IPv6 ' . $ip => [$ip];
        }
    }

    #[DataProvider('privateAddresses')]
    public function test_a_private_loopback_link_local_metadata_or_reserved_address_is_refused(string $ip): void
    {
        $this->assertFalse(OutboundUrl::isPublic($ip), $ip);
        $literal = str_contains($ip, ':') ? '[' . $ip . ']' : $ip;
        $this->assertSame(OutboundUrl::PRIVATE, OutboundUrl::refusal('https://' . $literal . '/hook'), 'written as such: ' . $ip);
        $this->dns['rebound.example.net'] = [[$ip]];
        $this->assertSame(OutboundUrl::PRIVATE, OutboundUrl::refusal('https://rebound.example.net/hook'), 'a name that resolves to it: ' . $ip);
        // One private address among public ones is enough: the connection could take any of them.
        $this->dns['mixed.example.net'] = [['93.184.215.14', $ip]];
        $this->assertSame(OutboundUrl::PRIVATE, OutboundUrl::refusal('https://mixed.example.net/hook'), 'among public ones: ' . $ip);
    }

    public function test_public_addresses_of_both_families_are_public(): void
    {
        foreach (['93.184.215.14', '1.1.1.1', '8.8.8.8', '100.63.255.255', '100.128.0.1', '172.15.255.255', '172.32.0.1', '192.167.1.1', '192.169.0.1',
                     '169.253.1.1', '198.17.255.255', '198.20.0.1', '223.255.255.255', '2606:4700::1111', '2a00:1450:4001:80b::200e', '2001:4860:4860::8888',
                     '2c0f:f248::1', '3ffe::1', '2620:fe::fe'] as $ip) {
            $this->assertTrue(OutboundUrl::isPublic($ip), $ip);
        }
        foreach (['', 'example.com', '256.1.1.1', '1.2.3', '::g'] as $not) { $this->assertFalse(OutboundUrl::isPublic($not), $not); }
    }

    public function test_numeric_hosts_curl_would_read_as_an_address_are_refused(): void
    {
        foreach (['http://2130706433/', 'http://0x7f000001/', 'http://0x7f.1/', 'http://127.1/', 'http://017700000001/', 'http://010.0.0.1/',
                     'http://127.000.000.001/', 'http://0177.0.0.1/', 'https://1.2.3.04/', 'https://example.123/'] as $url) {
            $this->assertSame(OutboundUrl::NUMERIC, OutboundUrl::refusal($url), $url);
        }
    }

    public function test_names_of_the_local_network_and_scourjet_s_own_are_refused(): void
    {
        foreach (['http://localhost/', 'http://localhost:80/', 'https://api.localhost/', 'https://printer.local/', 'https://metadata.google.internal/',
                     'https://intranet/', 'https://n8n/', 'https://router.lan/', 'https://nas.home.arpa/', 'https://box.localdomain/', 'https://metadata/'] as $url) {
            $this->assertSame(OutboundUrl::PRIVATE, OutboundUrl::refusal($url), $url);
        }
        $this->assertSame([], $this->asked, 'refused before any lookup');
        putenv('SCOURJET_PUBLIC_URL=https://scourjet.com');
        foreach (['https://scourjet.com/datasets/x', 'https://www.scourjet.com/', 'https://SCOURJET.com./x'] as $url) {
            $this->assertSame(OutboundUrl::OWN, OutboundUrl::refusal($url), $url);
        }
        $this->assertNull(OutboundUrl::refusal('https://hooks.example.com/x'));
    }

    public function test_this_server_s_own_addresses_are_refused_even_when_public(): void
    {
        $this->assertSame(OutboundUrl::PRIVATE, OutboundUrl::refusal('https://5.75.10.20/hook'));
        $this->assertSame(OutboundUrl::PRIVATE, OutboundUrl::refusal('https://[2a01:4f8:c0c:1234::1]/hook'));
        $this->assertSame(OutboundUrl::PRIVATE, OutboundUrl::refusal('https://[2a01:04f8:0c0c:1234:0:0:0:1]/hook'), 'in any spelling');
        $this->dns['me.example.org'] = [['5.75.10.20']];
        $this->assertSame(OutboundUrl::PRIVATE, OutboundUrl::refusal('https://me.example.org/hook'));
        $this->assertTrue(OutboundUrl::isPublic('5.75.10.20'), 'a public address, refused only because it is this server');
    }

    public function test_a_name_with_no_address_is_refused(): void
    {
        $this->assertSame(OutboundUrl::UNRESOLVED, OutboundUrl::refusal('https://nowhere.example.org/hook'));
    }

    public function test_the_call_is_checked_again_and_pinned_to_the_addresses_checked_against_dns_rebinding(): void
    {
        // Public when it is saved, private a moment later: the second look (just before the call) refuses it.
        $this->dns['rebind.example.org'] = [['93.184.215.14'], ['169.254.169.254']];
        $this->assertNull(OutboundUrl::refusal('https://rebind.example.org/hook'), 'at save');
        $this->assertSame(OutboundUrl::PRIVATE, OutboundUrl::inspect('https://rebind.example.org/hook')['why'], 'at the call');
        $this->assertSame(2, $this->asked['rebind.example.org'], 'looked up at each check, never remembered');

        // Allowed: curl connects only to the addresses just checked (its own lookup would be a third answer).
        $this->dns['pin.example.org'] = [['93.184.215.14', '2606:2800:21f:cb07:6820:80da:af6b:8b2c'], ['10.0.0.1']];
        $o = OutboundUrl::curlOptions(OutboundUrl::inspect('https://pin.example.org/hook'));
        $this->assertSame(['pin.example.org:443:93.184.215.14,[2606:2800:21f:cb07:6820:80da:af6b:8b2c]'], $o[CURLOPT_RESOLVE]);
        $this->assertFalse($o[CURLOPT_FOLLOWLOCATION], 'no redirect: a redirect would go wherever the other side says');
        $this->assertSame(0, $o[CURLOPT_MAXREDIRS]);
        $this->assertSame('', $o[CURLOPT_PROXY], 'no proxy from the environment');
        $this->assertSame('http,https', $o[CURLOPT_PROTOCOLS_STR]);
        $this->assertArrayNotHasKey(CURLOPT_RESOLVE, OutboundUrl::curlOptions(OutboundUrl::inspect('http://93.184.215.14/x')), 'an address as such needs no pin');
        $this->assertSame(['hooks.example.com:80:93.184.215.14'], OutboundUrl::curlOptions(OutboundUrl::inspect('http://hooks.example.com/x'))[CURLOPT_RESOLVE]);
        $this->expectException(\LogicException::class);
        OutboundUrl::curlOptions(OutboundUrl::inspect('https://10.0.0.1/'));
    }

    /** The pin does what it says: curl connects to the pinned address, not the one the name has, over IPv4 and IPv6. */
    public function test_curl_reaches_only_the_pinned_address(): void
    {
        $dir = TestDir::make('sj_outbound_');
        $procs = [];
        try {
            file_put_contents($dir . '/r.php', "<?php echo 'pinned:' . \$_SERVER['HTTP_HOST'];\n");
            foreach (['127.0.0.1' => '127.0.0.1', '[::1]' => '::1'] as $bind => $addr) {
                $log = $dir . '/s' . count($procs) . '.log';
                $p = proc_open(['php', '-S', $bind . ':0', $dir . '/r.php'], [0 => ['pipe', 'r'], 1 => ['file', $log, 'a'], 2 => ['file', $log, 'a']], $pipes, $dir, NoNetwork::childEnv([]));
                $procs[] = $p;
                $port = 0;
                for ($i = 0; $i < 200 && $port === 0; $i++) {
                    if (preg_match('#\(http://[^)]*:(\d+)\) started#', (string) @file_get_contents($log), $m) === 1) { $port = (int) $m[1]; }
                    elseif (!proc_get_status($p)['running']) { break; }
                    usleep(25000);
                }
                if ($port === 0) {
                    if ($addr === '::1') { continue; }   // no IPv6 loopback on this machine
                    $this->fail('the local server did not start: ' . @file_get_contents($log));
                }
                // A made-up name no resolver knows: only the pin can take curl there.
                $ch = curl_init('http://hook.pin.invalid:' . $port . '/');
                curl_setopt_array($ch, OutboundUrl::curlOptions(['why' => null, 'host' => 'hook.pin.invalid', 'port' => $port, 'addresses' => [$addr]])
                    + [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 10]);
                $this->assertSame('pinned:hook.pin.invalid:' . $port, curl_exec($ch), $addr . ': ' . curl_error($ch));
                $this->assertSame($addr, curl_getinfo($ch, CURLINFO_PRIMARY_IP));
                curl_close($ch);
            }
        } finally {
            foreach ($procs as $p) { proc_terminate($p, 9); proc_close($p); }
            TestDir::remove($dir, 'sj_outbound_');
        }
    }

    public function test_self_hosted_may_allow_its_own_network_but_never_the_metadata_service_and_hosted_never(): void
    {
        \App\Test\Support\HostedEdition::required($this);
        putenv(OutboundUrl::PRIVATE_OK_ENV . '=1');
        putenv('SCOURJET_EDITION=self-hosted');
        foreach (['http://localhost:5678/webhook', 'http://n8n:5678/hook', 'http://192.168.1.20:8080/', 'http://[fd12::1]:9000/', 'http://printer.local/'] as $url) {
            $this->dns['localhost'] = [['127.0.0.1']];
            $this->dns['n8n'] = [['172.18.0.4']];
            $this->dns['printer.local'] = [['192.168.1.30']];
            $this->assertNull(OutboundUrl::refusal($url), 'self-hosted, its own network allowed: ' . $url);
        }
        $this->assertSame(OutboundUrl::PRIVATE, OutboundUrl::refusal('http://169.254.169.254/latest/meta-data/'));
        $this->assertSame(OutboundUrl::PRIVATE, OutboundUrl::refusal('http://[fd00:ec2::254]/'));
        $this->dns['meta.example.org'] = [['100.100.100.200']];
        $this->assertSame(OutboundUrl::PRIVATE, OutboundUrl::refusal('http://meta.example.org/'));
        $this->assertSame(OutboundUrl::SCHEME, OutboundUrl::refusal('gopher://localhost/'));

        putenv('SCOURJET_EDITION=hosted');
        $this->assertSame(OutboundUrl::PRIVATE, OutboundUrl::refusal('http://192.168.1.20/'), 'hosted ignores the switch');
        $this->assertSame(OutboundUrl::PORT, OutboundUrl::refusal('https://hooks.example.com:5678/'));
    }

    public function test_without_a_stand_in_a_lookup_in_the_suite_is_refused_by_the_network_guard(): void
    {
        if (!NoNetwork::active()) { $this->markTestSkipped('the network guard is off'); }
        OutboundUrl::resolveWith(null);
        // This refusal is the point of the test: it goes to a log of its own, so it does not fail the test (NoNetworkTest::refused).
        $dir = TestDir::make('sj_outbound_');
        $runLog = (string) getenv(NoNetwork::LOG_ENV);
        putenv(NoNetwork::LOG_ENV . '=' . $dir . '/refusals.jsonl');
        try {
            OutboundUrl::refusal('https://hooks.slack.com/services/T0/B0/x');
            $this->fail('the system resolver was asked');
        } catch (NetworkRefused $e) {
            $this->assertStringContainsString('the webhook address check', $e->getMessage());
        } finally {
            putenv(NoNetwork::LOG_ENV . '=' . $runLog);
            TestDir::remove($dir, 'sj_outbound_');
        }
    }
}

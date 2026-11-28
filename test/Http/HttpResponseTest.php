<?php
namespace App\Test\Http;

use App\Lib\Harvester\Http\HttpResponse;
use PHPUnit\Framework\TestCase;

class HttpResponseTest extends TestCase
{
    public function test_header_lookup_is_case_insensitive(): void
    {
        $r = new HttpResponse(200, '{}', ['Ujb-Credits' => '25', 'Content-Type' => 'application/json']);
        $this->assertSame('25', $r->header('ujb-credits'));
        $this->assertSame('application/json', $r->header('CONTENT-TYPE'));
        $this->assertNull($r->header('x-missing'));
    }

    public function test_json_decodes_body(): void
    {
        $r = new HttpResponse(200, '{"a":1}', []);
        $this->assertSame(['a' => 1], $r->json());
    }

    public function test_a_redirect_names_its_target_as_an_absolute_address(): void
    {
        $from = 'https://a.test/dir/page?x=1#top';
        $to = static fn(int $status, string $location): ?string => (new HttpResponse($status, '', ['Location' => $location]))->redirectTo($from);
        $this->assertSame('https://b.test/2', $to(301, 'https://b.test/2'));
        $this->assertSame('https://b.test/2', $to(302, '//b.test/2'), 'scheme-relative: the scheme of the page');
        $this->assertSame('https://a.test/root', $to(303, '/root'));
        $this->assertSame('https://a.test/dir/next?y=2', $to(307, 'next?y=2'));
        $this->assertSame('https://a.test/other', $to(308, '../other'));
        $this->assertSame('https://a.test/dir/page?z=3', $to(301, '?z=3'));
        $this->assertSame('ftp://a.test/f', $to(301, 'ftp://a.test/f'), 'any scheme is named; the caller decides what it follows');
        $this->assertNull($to(200, '/x'), 'not a redirect');
        $this->assertNull($to(304, '/x'), 'not a redirect');
        $this->assertNull((new HttpResponse(301, ''))->redirectTo($from), 'no Location');
        $this->assertSame('https://a.test:8443/b', (new HttpResponse(302, '', ['location' => ' /b ']))->redirectTo('https://a.test:8443/a'));
    }
}

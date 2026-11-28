<?php

declare(strict_types=1);

namespace App\Test\Engine\Integrity;

use App\Lib\Engine\Integrity\Domain;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class DomainTest extends TestCase
{
    /**
     * @covers-rule R8
     * @see hosts
     */
    #[DataProvider('hosts')]
    public function test_a_host_reduces_to_its_registrable_domain(string $host, string $expected): void
    {
        $this->assertSame($expected, Domain::registrable($host));
    }

    /** @return array<string, array{0: string, 1: string}> */
    public static function hosts(): array
    {
        return [
            'plain com' => ['www.ibm.com', 'ibm.com'],
            'country tld' => ['shop.bmw.de', 'bmw.de'],
            'two-part suffix' => ['news.bbc.co.uk', 'bbc.co.uk'],
            'com.br' => ['acme.com.br', 'acme.com.br'],
            'private section keeps tenants apart' => ['a.github.io', 'a.github.io'],
            'private section, deeper host' => ['www.b.github.io', 'b.github.io'],
            'unknown tld' => ['www.x.example', 'x.example'],
            'host is a public suffix' => ['co.uk', 'co.uk'],
            'ip address' => ['192.0.2.1', '192.0.2.1'],
            'single label' => ['localhost', 'localhost'],
            'case, spaces and trailing dot' => [' WWW.IBM.Com. ', 'ibm.com'],
            'wildcard rule' => ['a.b.foo.ck', 'b.foo.ck'],
            'exception rule' => ['a.www.ck', 'www.ck'],
            'punycode host' => ['www.xn--bcher-kva.example', 'bücher.example'],
        ];
    }

    /**
     * @covers-rule R8
     */
    public function test_a_custom_list_path_is_honoured(): void
    {
        $path = (getenv('TMPDIR') ?: sys_get_temp_dir()) . '/psl_' . uniqid() . '.dat';
        file_put_contents($path, "// test\nzz\nco.zz\n");
        try {
            $this->assertSame('a.co.zz', Domain::registrable('www.a.co.zz', $path));
        } finally {
            unlink($path);
        }
    }

    /**
     * @covers-rule R8
     */
    public function test_a_missing_suffix_list_throws(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('/no/such/psl.dat');
        Domain::registrable('www.a.co.uk', '/no/such/psl.dat');
    }
}

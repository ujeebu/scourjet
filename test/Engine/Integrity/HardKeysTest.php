<?php

declare(strict_types=1);

namespace App\Test\Engine\Integrity;

use App\Lib\Engine\Contract\ColumnSpec;
use App\Lib\Engine\Integrity\Integrity;
use PHPUnit\Framework\TestCase;

final class HardKeysTest extends TestCase
{
    /**
     * @param array<string, string> $types column name => type
     * @return list<ColumnSpec>
     */
    private static function cols(array $types, array $registries = []): array
    {
        $out = [];
        foreach ($types as $name => $type) {
            $out[] = new ColumnSpec($name, $type, false, registry: $registries[$name] ?? '');
        }
        return $out;
    }

    /**
     * @covers-rule R8
     */
    public function test_hard_keys_come_from_domain_phone_and_registry(): void
    {
        $keys = Integrity::hardKeys(
            ['site' => 'https://www.x.example/contact', 'tel' => '+212 522 345 678', 'rc' => 'siren:123456782', 'name' => 'Acme'],
            self::cols(['site' => 'url', 'tel' => 'phone', 'rc' => 'registry_id', 'name' => 'name']),
        );
        $this->assertSame(['domain:x.example', 'phone:+212522345678', 'reg:siren:123456782'], $keys);
    }

    /**
     * @covers-rule R8
     */
    public function test_a_short_phone_a_placeholder_and_an_empty_value_give_no_key(): void
    {
        $keys = Integrity::hardKeys(
            ['a' => '1234-5678', 'b' => '2125200xxxx0', 'c' => '', 'd' => ''],
            self::cols(['a' => 'phone', 'b' => 'phone', 'c' => 'url', 'd' => 'registry_id']),
            'MA',
        );
        $this->assertSame([], $keys);
    }

    /**
     * @covers-rule R8
     */
    public function test_a_schemeless_url_gives_its_domain_and_keys_are_deduplicated(): void
    {
        $keys = Integrity::hardKeys(['a' => 'shop.x.example/p', 'b' => 'http://x.example'], self::cols(['a' => 'url', 'b' => 'url']));
        $this->assertSame(['domain:x.example'], $keys);
    }

    /**
     * Area codes and country codes are part of the line: the last nine digits are not.
     *
     * @covers-rule R8
     */
    public function test_phones_that_share_their_last_nine_digits_key_apart(): void
    {
        $key = static fn (string $phone, string $region = ''): array => Integrity::hardKeys(['t' => $phone], self::cols(['t' => 'phone']), $region);
        $this->assertSame(['phone:+12125550123'], $key('+1 212 555 0123'));
        $this->assertSame(['phone:+13125550123'], $key('+1 312 555 0123'));
        $this->assertNotSame($key('+44 20 7946 0123'), $key('+44 30 7946 0123'));
        $this->assertSame(['phone:+212522345678'], $key('+212 5 22 34 56 78'));
        $this->assertSame(['phone:+33522345678'], $key('+33 5 22 34 56 78'));
    }

    /**
     * @covers-rule R8
     */
    public function test_a_national_phone_keys_only_with_the_contracts_region(): void
    {
        $key = static fn (string $phone, string $region = ''): array => Integrity::hardKeys(['t' => $phone], self::cols(['t' => 'phone']), $region);
        $this->assertSame(['phone:+212522345678'], $key('05 22 34 56 78', 'MA'));
        $this->assertSame(['phone:+212522345678'], $key('+212 (0)5 22 34 56 78', 'MA'));
        $this->assertSame([], $key('05 22 34 56 78'), 'no region: a national number names no country, so no key');
        $this->assertSame(['phone:+4755123456'], $key('55 12 34 56', 'NO'));
        $this->assertSame(['phone:+4963211234'], $key('06321 1234', 'DE'));
        $this->assertSame([], $key('12345', 'FR'), 'a number that does not parse gives no key');
        $this->assertSame([], $key('05 22 34 56 78', 'zz'), 'an unknown region is no region');
    }

    /**
     * @covers-rule R8
     */
    public function test_a_phone_known_to_be_shared_gives_no_key(): void
    {
        $fields = ['t' => '+212 6 61 23 45 67'];
        $this->assertSame(['phone:+212661234567'], Integrity::hardKeys($fields, self::cols(['t' => 'phone'])));
        $this->assertSame([], Integrity::hardKeys($fields, self::cols(['t' => 'phone']), 'MA', [], ['0661234567']));
        $this->assertSame([], Integrity::hardKeys($fields, self::cols(['t' => 'phone']), '', [], ['+212661234567']));
    }

    /**
     * @covers-rule R8
     */
    public function test_a_registry_id_keys_by_its_columns_scheme_with_or_without_spaces(): void
    {
        $cols = self::cols(['siren' => 'registry_id'], ['siren' => 'siren']);
        $this->assertSame(['reg:siren:123456782'], Integrity::hardKeys(['siren' => '123456782'], $cols));
        $this->assertSame(['reg:siren:123456782'], Integrity::hardKeys(['siren' => '123 456 782'], $cols));
        $this->assertSame(['reg:siren:123456782'], Integrity::hardKeys(['siren' => 'SIREN: 123.456.782'], $cols));
        $this->assertSame(['reg:orgnr:123456785'], Integrity::hardKeys(['nr' => '123 456 785'], self::cols(['nr' => 'registry_id'], ['nr' => 'orgnr'])));
    }

    /**
     * @covers-rule R8
     */
    public function test_an_invalid_registry_id_or_an_unknown_scheme_gives_no_key(): void
    {
        $cols = self::cols(['siren' => 'registry_id'], ['siren' => 'siren']);
        foreach (['12345678', '1234567890', '123456789', '12345678A', 'n/a'] as $bad) {
            $this->assertSame([], Integrity::hardKeys(['siren' => $bad], $cols), $bad);
        }
        $this->assertSame([], Integrity::hardKeys(['nr' => '123456786'], self::cols(['nr' => 'registry_id'], ['nr' => 'orgnr'])), 'check digit');
        $this->assertSame([], Integrity::hardKeys(['r' => '123456782'], self::cols(['r' => 'registry_id'])), 'no scheme');
        $this->assertSame([], Integrity::hardKeys(['r' => 'nope:123456782'], self::cols(['r' => 'registry_id'])), 'unknown scheme');
        $this->assertSame([], Integrity::hardKeys(['r' => 'orgnr:123456782'], $cols), 'a value naming another scheme than its column');
    }

    /**
     * A register number repeats across the courts that keep registers, so it keys only with its court.
     *
     * @covers-rule R8
     */
    public function test_a_court_register_number_keys_only_with_its_court(): void
    {
        $cols = self::cols(['hr' => 'registry_id'], ['hr' => 'handelsregister']);
        $a = Integrity::hardKeys(['hr' => 'Amtsgericht Mainz, HRB 41234'], $cols);
        $this->assertSame(['reg:handelsregister:MAINZ HRB 41234'], $a);
        $this->assertSame($a, Integrity::hardKeys(['hr' => 'HRB 41234, AG Mainz'], $cols));
        $this->assertNotSame($a, Integrity::hardKeys(['hr' => 'Amtsgericht Bad Kreuznach HRB 41234'], $cols));
        $this->assertSame([], Integrity::hardKeys(['hr' => 'HRB 41234'], $cols), 'no court');
    }

    /**
     * @covers-rule R8
     */
    public function test_person_linked_columns_and_unknown_fields_give_no_key(): void
    {
        $cols = [new ColumnSpec('direct', 'phone', false, person: true), new ColumnSpec('owner', 'person', false), new ColumnSpec('site', 'url', false)];
        $this->assertSame([], Integrity::hardKeys(['direct' => '+212 6 61 23 45 67', 'owner' => 'x.example', 'other' => '+212 6 61 23 45 67'], $cols));
        $named = [new ColumnSpec('contact_phone', 'phone', false), new ColumnSpec('ceo_site', 'url', false)];
        $this->assertSame([], Integrity::hardKeys(['contact_phone' => '+212 6 61 23 45 67', 'ceo_site' => 'https://jane.example'], $named), 'person-named columns, by token');
    }

    /** @return array<string, mixed> */
    private static function config(string $file): array
    {
        return json_decode((string) file_get_contents(__DIR__ . '/../../../app/Config/' . $file), true, 512, JSON_THROW_ON_ERROR);
    }

    /**
     * @covers-rule R8
     */
    public function test_a_social_profile_url_gives_no_domain_key(): void
    {
        $host = self::config('own_website.json')['social_hosts'][0];
        $types = ['site' => 'url'];
        $a = Integrity::hardKeys(['site' => "https://www.$host/acme-one"], self::cols($types));
        $b = Integrity::hardKeys(['site' => "https://$host/other-co"], self::cols($types));
        $this->assertSame([], $a);
        $this->assertSame([], $b);
        $this->assertSame([], Integrity::hardKeys(['site' => 'https://' . self::config('non_source_hosts.json')['hosts'][0] . '/p'], self::cols($types)));
        $this->assertSame([], Integrity::hardKeys(['site' => 'https://' . self::config('own_website.json')['site_builder_hosts'][0] . '/p'], self::cols($types)));
    }

    /**
     * @covers-rule R8
     */
    public function test_a_link_host_with_any_tld_gives_no_domain_key(): void
    {
        $any = array_values(array_filter(self::config('own_website.json')['link_hosts'], static fn (string $h): bool => str_ends_with($h, '.')));
        $this->assertNotSame([], $any);
        foreach ($any as $h) {
            foreach (['com', 'de', 'co.uk'] as $tld) {
                $this->assertSame([], Integrity::hardKeys(['u' => "https://www.$h$tld/maps"], self::cols(['u' => 'url'])), "$h$tld");
            }
        }
        $this->assertSame(['domain:notgoogle.example'], Integrity::hardKeys(['u' => 'https://notgoogle.example'], self::cols(['u' => 'url'])));
    }

    /**
     * @covers-rule R8
     */
    public function test_a_domain_known_to_be_shared_gives_no_key(): void
    {
        $fields = ['u' => 'https://www.x.example/a'];
        $this->assertSame(['domain:x.example'], Integrity::hardKeys($fields, self::cols(['u' => 'url'])));
        $this->assertSame([], Integrity::hardKeys($fields, self::cols(['u' => 'url']), '', ['x.example']));
    }

    /**
     * @covers-rule R8
     */
    public function test_an_ip_or_bare_suffix_gives_no_domain_key(): void
    {
        foreach (['http://192.0.2.1/a', 'http://localhost/a', 'https://co.uk/x', 'https://com.br'] as $url) {
            $this->assertSame([], Integrity::hardKeys(['u' => $url], self::cols(['u' => 'url'])), $url);
        }
    }
}

<?php
namespace Test\Entity;

use App\Lib\Harvester\Entity\IdentityTokens;
use App\Lib\Harvester\Entity\Normalizer;
use PHPUnit\Framework\TestCase;

final class NormalizerTest extends TestCase
{
    public function test_phone_normalised_to_e164_with_region(): void
    {
        // ISO2 scope.
        $n = Normalizer::forLocation('MA');
        $this->assertSame(['MA'], $n->regions());
        $this->assertSame('+212522123456', $n->phone('0522 12 34 56'));
        $this->assertSame('+212522123456', $n->phone('+212 (0)5 22-12-34-56'));
        $this->assertSame('+212522123456', $n->phone('00212 522 123 456'));

        // A country name maps through the ISO list.
        $fr = Normalizer::forLocation('France');
        $this->assertSame(['FR'], $fr->regions());
        $this->assertSame('+33142685300', $fr->phone('01 42 68 53 00'));

        // Several countries: each region is tried until the number is valid for one.
        $multi = Normalizer::forLocation(['United States', 'Morocco']);
        $this->assertSame(['US', 'MA'], $multi->regions());
        $this->assertSame('+16502530000', $multi->phone('(650) 253-0000'));
        $this->assertSame('+212522123456', $multi->phone('0522-123456'));

        // Nothing usable.
        $this->assertNull($n->phone(''));
        $this->assertNull($n->phone('n/a'));
        $this->assertSame([], Normalizer::regionsFrom('Nowhere Land'));
    }

    public function test_phone_extension_is_stripped_in_both_forms(): void
    {
        // A switchboard's extension is not part of the number: the maps record and the
        // directory entry of one place meet on the same key, with or without the library.
        $lib = Normalizer::forLocation('MA');
        $digits = Normalizer::forLocation('MA', [], false);
        $cases = ['0522 12 34 56 ext. 12' => '522123456', '+212 522-123456 x12' => '212522123456',
            '0522123456 #204' => '522123456', '+212522123456;ext=7' => '212522123456'];
        foreach ($cases as $raw => $digitsKey) {
            $this->assertSame('+212522123456', $lib->phone($raw), $raw);
            $this->assertSame($digitsKey, $digits->phone($raw), $raw);
        }
    }

    public function test_phone_falls_back_to_digits_without_the_library(): void
    {
        $n = Normalizer::forLocation('MA', [], false);
        $this->assertFalse($n->usesPhoneLibrary());
        $this->assertSame('212522123456', $n->phone('+212 522-12-34-56'));
        $this->assertSame('522123456', $n->phone('0522 12 34 56'), 'a trunk 0 is dropped');
        $this->assertSame('212522123456', $n->phone('00212 522 12 34 56'), 'a leading 00 is dropped');
        $this->assertSame('522123456', (new Normalizer())->phone('0522 12 34 56'), 'no region: digits-only form');
        $this->assertNull($n->phone('12-34'), 'too few digits to be a key');
        $this->assertTrue(Normalizer::forLocation('MA')->usesPhoneLibrary());
    }

    public function test_website_host_strips_www_and_skips_non_source_and_listing_hosts(): void
    {
        $n = new Normalizer([], ['listings.example']);
        $this->assertSame('clinic-one.example', $n->website('https://www.Clinic-One.example/contact?x=1'));
        $this->assertSame('clinic-one.example', $n->website('clinic-one.example'));
        $this->assertNull($n->website('https://www.facebook.com/someone'), 'a social host is never the entity site');
        $this->assertNull($n->website('https://listings.example/profile/12'), 'a listing host is never the entity site');
        $this->assertNull($n->website('https://city.listings.example/p/3'));
        $this->assertNull($n->website(''));
    }

    public function test_email_is_lowercased(): void
    {
        $n = new Normalizer();
        $this->assertSame('info@clinic-one.example', $n->email('  Info@Clinic-One.EXAMPLE '));
        $this->assertSame('info@clinic-one.example', $n->email('mailto:info@clinic-one.example'));
        $this->assertNull($n->email('not an email'));
    }

    public function test_identity_tokens_fold_and_drop_honorifics(): void
    {
        $this->assertSame(['diouri', 'el', 'hicham', 'oulam'], IdentityTokens::of('Diouri El Oulam Hicham'));
        $this->assertSame(['diouri', 'eloulam', 'hicham'], IdentityTokens::of('Dr. Eloulam hicham DIOURI'));
        $this->assertSame(['helene', 'lefevre'], IdentityTokens::of('Mme. Hélène LEFÈVRE'));
        $this->assertSame(['jane', 'smith'], IdentityTokens::of('Prof Jane Smith, '));
        $this->assertSame(['ann', 'lee', 'ms'], IdentityTokens::of('Mrs. Ann  Lee (Ms)'), 'only leading titles are dropped');
        $this->assertSame(['dame', 'edna', 'jones'], IdentityTokens::of('Edna Dame Jones'));
        $this->assertSame(['m', 'smith'], IdentityTokens::of('Dr. M. Smith'), 'a single letter is an initial, never a title');
        $this->assertSame(['m', 'smith'], IdentityTokens::of('M. Smith'));
        $this->assertSame([], IdentityTokens::of('Dr.'));

        // The honorific list is data, defined once: titles only, dotted forms included.
        foreach (['dr', 'dr.', 'pr', 'prof', 'mr', 'mrs', 'ms', 'mme', 'mlle', 'sir', 'dame'] as $h) {
            $this->assertContains($h, IdentityTokens::honorifics());
        }
        foreach (IdentityTokens::honorifics() as $h) {
            $this->assertGreaterThan(1, strlen(rtrim($h, '.')), "single letters are initials, not titles: $h");
        }
        $this->assertLessThanOrEqual(40, count(IdentityTokens::honorifics()), 'titles of a few languages, not a dictionary');
    }

    public function test_locality_tokens_come_from_location_role_or_place_named_fields(): void
    {
        $schema = [
            ['name' => 'name', 'type' => 'string', 'role' => 'identity'],
            ['name' => 'street_address', 'type' => 'string', 'role' => 'contact'],
            ['name' => 'zone', 'type' => 'string', 'role' => 'location'],
            ['name' => 'notes', 'type' => 'string', 'role' => 'value'],
        ];
        $this->assertSame(['street_address', 'zone'], Normalizer::localityFieldNames($schema));
        $this->assertSame('name', Normalizer::identityFieldName($schema));
        // Address words in the form they are compared in: "Road" is rd, "North" is n.
        $this->assertSame(['12', 'harbour', 'rd', 'n'], (new Normalizer())->localityTokens(
            ['name' => 'X', 'street_address' => '12, Harbour Road', 'zone' => 'North', 'notes' => 'ignored'], $schema));

        $this->assertSame([], Normalizer::localityFieldNames([['name' => 'name', 'type' => 'string'], ['name' => 'phone', 'type' => 'phone']]));
        $this->assertSame('title', Normalizer::identityFieldName([['name' => 'title', 'type' => 'string', 'role' => 'value'], ['name' => 'p', 'type' => 'phone']]));
    }
}

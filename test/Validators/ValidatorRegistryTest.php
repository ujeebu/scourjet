<?php
namespace App\Test\Validators;

use App\Lib\Harvester\Validators\GeoValidator;
use App\Lib\Harvester\Validators\PhoneValidator;
use App\Lib\Harvester\Validators\ValidatorRegistry;
use PHPUnit\Framework\TestCase;

class ValidatorRegistryTest extends TestCase
{
    public function test_resolves_plain_and_parametrized_specs(): void
    {
        $reg = new ValidatorRegistry();
        $ma = $reg->resolve('phone:MA');
        $this->assertInstanceOf(PhoneValidator::class, $ma, 'one phone path for every country');
        $this->assertSame('+212522360890', $ma->validate('0522 36 08 90')->normalized);
        $this->assertSame('+33545694555', $ma->validate('+33 5 45 69 45 55')->normalized, 'never dropped, never re-prefixed');
        $this->assertSame('0522 36 08 90', $reg->resolve('phone:MA', null, ['FR'])->validate('0522 36 08 90')->normalized, 'a page signal elsewhere keeps it as written');
        $geo = $reg->resolve('geo:Austin');
        $this->assertInstanceOf(GeoValidator::class, $geo);
        $this->assertTrue($geo->validate('100 Main St, Austin')->valid);
        $this->assertFalse($geo->validate('100 Main St, Dallas')->valid);
    }

    public function test_unknown_spec_returns_null(): void
    {
        $this->assertNull((new ValidatorRegistry())->resolve('nonsense:foo'));
    }
}

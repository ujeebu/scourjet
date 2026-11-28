<?php
namespace App\Test;

use App\Lib\Harvester\Field;
use PHPUnit\Framework\TestCase;

class FieldTest extends TestCase
{
    public function test_explicit_role_is_respected_and_lowercased(): void
    {
        $f = new Field('whatever', 'string', false, 'med', null, [], 'Identity');
        $this->assertSame('identity', $f->role);
    }

    public function test_explicit_role_value_preserved(): void
    {
        $f = new Field('x', 'string', false, 'med', null, [], 'VALUE');
        $this->assertSame('value', $f->role);
    }

    public function test_url_name_infers_meta(): void
    {
        $f = new Field('url');
        $this->assertSame('meta', $f->role);
    }

    public function test_url_type_infers_meta(): void
    {
        $f = new Field('website', 'url');
        $this->assertSame('meta', $f->role);
    }

    public function test_phone_type_infers_contact(): void
    {
        $f = new Field('phone_number', 'phone');
        $this->assertSame('contact', $f->role);
    }

    public function test_address_name_infers_contact(): void
    {
        $f = new Field('address');
        $this->assertSame('contact', $f->role);
    }

    public function test_title_name_infers_identity(): void
    {
        $f = new Field('title');
        $this->assertSame('identity', $f->role);
    }

    public function test_price_name_infers_value(): void
    {
        $f = new Field('price');
        $this->assertSame('value', $f->role);
    }

    public function test_name_field_infers_identity(): void
    {
        $f = new Field('name');
        $this->assertSame('identity', $f->role);
    }

    public function test_company_field_infers_identity(): void
    {
        $f = new Field('company');
        $this->assertSame('identity', $f->role);
    }

    public function test_email_name_infers_contact(): void
    {
        $f = new Field('email');
        $this->assertSame('contact', $f->role);
    }

    public function test_null_role_falls_back_to_inference(): void
    {
        $f = new Field('availability', 'string', false, 'med', null, [], null);
        $this->assertSame('value', $f->role);
    }

    public function test_empty_string_role_falls_back_to_inference(): void
    {
        $f = new Field('name', 'string', false, 'med', null, [], '');
        $this->assertSame('identity', $f->role);
    }
}

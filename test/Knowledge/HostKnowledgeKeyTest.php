<?php
namespace Test\Knowledge;

use App\Lib\Harvester\Enrich\DetailPhase;
use App\Lib\Harvester\Entity\SchemaFields;
use App\Lib\Harvester\Field;
use App\Lib\Harvester\Knowledge\HostKnowledge;
use PHPUnit\Framework\TestCase;

/** Host knowledge keys a field by what it is, generically: its type, else its name. */
final class HostKnowledgeKeyTest extends TestCase
{
    public function test_a_field_is_keyed_by_a_type_that_says_what_it_is_else_by_its_name(): void
    {
        $this->assertSame('phone', HostKnowledge::fieldKey(['name' => 'tel', 'type' => 'phone', 'role' => 'contact']));
        $this->assertSame('price', HostKnowledge::fieldKey(['name' => 'Prix TTC', 'type' => 'price']));
        $this->assertSame('date', HostKnowledge::fieldKey(new Field('opened', 'date')));
        $this->assertSame('text:opening_hours', HostKnowledge::fieldKey(['name' => 'Opening Hours', 'type' => 'string', 'role' => 'value']));
        $this->assertSame('text:rating', HostKnowledge::fieldKey(['name' => 'rating', 'type' => 'number']));
        $this->assertSame('text:adresse_postale', HostKnowledge::fieldKey(['name' => 'Adresse-postale', 'role' => 'contact']));
    }

    public function test_every_non_identity_field_a_page_can_give_is_a_detail_candidate(): void
    {
        $schema = [
            ['name' => 'name', 'type' => 'string', 'role' => 'identity'],
            ['name' => 'price', 'type' => 'price', 'role' => 'value'],
            ['name' => 'opening_hours', 'type' => 'string', 'role' => 'value'],
            ['name' => 'phone', 'type' => 'phone', 'role' => 'contact'],
            ['name' => 'website', 'type' => 'url', 'role' => 'contact'],
            ['name' => 'profile_url', 'type' => 'url', 'role' => 'meta'],
        ];
        $this->assertSame(['price', 'opening_hours', 'phone', 'website'], DetailPhase::candidateFields($schema),
            'the identity is never one; a url field only when it is an own site');
    }

    public function test_a_wanted_identity_column_after_the_primary_one_is_a_detail_candidate(): void
    {
        // A paper listed without its DOI is stored incomplete: its detail page is read for the DOI.
        $schema = [
            ['name' => 'title', 'type' => 'string', 'role' => 'identity'],
            ['name' => 'authors', 'type' => 'string', 'role' => 'identity'],
            ['name' => 'doi', 'type' => 'string', 'role' => 'identity'],
            ['name' => 'journal', 'type' => 'string', 'role' => 'value'],
        ];
        $this->assertSame(['authors', 'doi', 'journal'], DetailPhase::candidateFields($schema));
    }

    public function test_two_fields_of_one_type_are_kept_apart_by_name(): void
    {
        $schema = [['name' => 'name', 'role' => 'identity'], ['name' => 'price', 'type' => 'price'], ['name' => 'Sale price', 'type' => 'price'],
            ['name' => 'phone', 'type' => 'phone']];
        $this->assertSame('price:price', HostKnowledge::fieldKey($schema[1], $schema));
        $this->assertSame('price:sale_price', HostKnowledge::fieldKey($schema[2], $schema));
        $this->assertSame('phone', HostKnowledge::fieldKey($schema[3], $schema), 'the only one of its type');
    }

    public function test_the_storage_types_are_data(): void
    {
        $json = json_decode((string) file_get_contents(__DIR__ . '/../../app/Config/field_storage_types.json'), true);
        $this->assertContains('string', $json['types']);
        $this->assertNotContains('price', $json['types']);
        $this->assertSame(['name', 'website'], SchemaFields::pageReadable([['name' => 'name', 'role' => 'identity'],
            ['name' => 'website', 'type' => 'url'], ['name' => 'profile_url', 'type' => 'url', 'role' => 'meta']]));
    }
}

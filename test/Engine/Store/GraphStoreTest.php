<?php

declare(strict_types=1);

namespace App\Test\Engine\Store;

use App\Lib\Engine\Contract\ColumnSpec;
use App\Lib\Engine\Contract\JobContract;
use App\Lib\Engine\Contract\PersonGuard;
use App\Lib\Engine\Store\GraphStore;

final class GraphStoreTest extends DbTestCase
{
    private function store(): GraphStore
    {
        return new GraphStore(self::$db);
    }

    /** A contract with these columns (name => type); a name ending in '*' is flagged as about a person. */
    private static function contract(array $columns = []): JobContract
    {
        $cols = [];
        foreach ($columns + ['city' => 'text', 'size' => 'text', 'phone' => 'phone', 'registry_id' => 'registry_id'] as $name => $type) {
            $cols[] = new ColumnSpec(rtrim($name, '*'), $type, false, person: str_ends_with($name, '*'));
        }
        return new JobContract('company', [], [], null, $cols, '', [], 10);
    }

    private function obs(GraphStore $g, int $id, string $field, string $value, int $at, string $url = 'https://src.example/p'): void
    {
        $g->observe(self::contract(), $id, $field, $value, $url, sha1($url), $at, 'extractor', 0.9);
    }

    /** @covers-rule R8 */
    public function test_an_entity_is_found_again_by_any_of_its_keys(): void
    {
        $g = $this->store();
        $id = $g->entityFor('company', ['domain:a-' . uniqid() . '.test', 'phone:' . random_int(100000000, 900000000)]);
        $keys = self::$db->prepare('select hard_key from entity_keys where entity_id = ?');
        $keys->execute([$id]);
        $all = $keys->fetchAll(\PDO::FETCH_COLUMN);
        self::assertCount(2, $all);
        foreach ($all as $k) {
            self::assertSame($id, $g->entityFor('company', [$k]));
        }
    }

    /** @covers-rule R8 */
    public function test_a_new_key_is_attached_to_the_entity_found(): void
    {
        $g = $this->store();
        $a = 'domain:b-' . uniqid();
        $b = 'registry:' . uniqid();
        $id = $g->entityFor('company', [$a]);
        self::assertSame($id, $g->entityFor('company', [$a, $b]));
        self::assertSame($id, $g->entityFor('company', [$b]));
    }

    /** @covers-rule R8 */
    public function test_keys_owned_by_two_entities_are_reported_not_merged(): void
    {
        $g = $this->store();
        $a = 'domain:c-' . uniqid();
        $b = 'domain:d-' . uniqid();
        $c = 'phone:' . uniqid();
        $idA = $g->entityFor('company', [$a]);
        $idB = $g->entityFor('company', [$b]);
        self::assertNotSame($idA, $idB);
        self::assertSame($idA, $g->entityFor('company', [$a, $b, $c]));
        self::assertSame($idB, $g->entityFor('company', [$b]), 'the second entity keeps its key');
        self::assertSame($idA, $g->entityFor('company', [$c]), 'the free key joined the first');
        self::assertSame([['key' => $b, 'owner' => $idB, 'wanted' => $idA]], $g->conflicts());
    }

    public function test_an_empty_key_list_is_refused(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->store()->entityFor('company', []);
    }

    /** @covers-rule R1 */
    public function test_an_observation_is_stored_with_its_source(): void
    {
        $g = $this->store();
        $id = $g->entityFor('company', ['domain:e-' . uniqid()]);
        $g->observe(self::contract(), $id, 'phone', '+212 5 22-33 44 55', 'https://src.example/contact', str_repeat('a', 40), 1700000000, 'extractor', 0.8);
        $row = self::$db->query("select * from observations where entity_id = $id")->fetch(\PDO::FETCH_ASSOC);
        self::assertSame('+212 5 22-33 44 55', $row['value']);
        self::assertSame('212522334455', $row['value_norm']);
        self::assertSame('https://src.example/contact', $row['source_url']);
        self::assertSame(str_repeat('a', 40), $row['source_hash']);
        self::assertSame(1700000000, (int) $row['fetched_at']);
        self::assertSame('extractor', $row['via']);
        self::assertEqualsWithDelta(0.8, (float) $row['confidence'], 1e-6);
    }

    public function test_a_type_outside_the_normalizer_set_uses_the_text_rule(): void
    {
        $g = $this->store();
        $id = $g->entityFor('company', ['domain:f-' . uniqid()]);
        $g->observe(self::contract(), $id, 'registry_id', '  RC  123 ', 'https://s.example/', sha1('x'), 5, 'm', 1.0);
        self::assertSame('rc 123', self::$db->query("select value_norm from observations where entity_id = $id")->fetchColumn());
    }

    public function test_a_person_field_is_refused_by_the_shared_graph(): void
    {
        $g = $this->store();
        $id = $g->entityFor('company', ['domain:g-' . uniqid()]);
        try {
            $g->observe(self::contract(['ceo' => 'person', 'title' => 'role']), $id, 'ceo', 'Jane Doe', 'https://s.example/', sha1('x'), 5, 'm', 1.0);
            self::fail('expected refusal');
        } catch (\DomainException $e) {
            self::assertSame('person data stays per customer: ceo', $e->getMessage());
        }
        self::assertSame(0, (int) self::$db->query("select count(*) from observations where entity_id = $id")->fetchColumn());
    }

    public function test_a_person_type_or_role_type_is_refused_whatever_the_field(): void
    {
        $g = $this->store();
        $id = $g->entityFor('company', ['domain:h-' . uniqid()]);
        foreach (['person', 'role', 'Person', ' role', 'ROLE '] as $type) {
            try {
                $g->observe(self::contract(['team' => $type]), $id, 'team', 'x', 'https://s.example/', sha1('x'), 5, 'm', 1.0);
                self::fail('expected refusal for ' . $type);
            } catch (\DomainException $e) {
                self::assertSame('person data stays per customer: team', $e->getMessage());
            }
        }
    }

    public function test_a_column_flagged_as_about_a_person_is_refused_whatever_its_type(): void
    {
        $g = $this->store();
        $id = $g->entityFor('company', ['domain:fl-' . uniqid()]);
        $c = self::contract(['profile*' => 'url', 'direct*' => 'phone', 'mail*' => 'email']);
        foreach (['profile' => 'https://social.example/in/jane', 'direct' => '+212 6 61 23 45 67', 'mail' => 'jane@x.example'] as $field => $value) {
            try {
                $g->observe($c, $id, $field, $value, 'https://s.example/', sha1('x'), 5, 'm', 1.0);
                self::fail('expected refusal for ' . $field);
            } catch (\DomainException $e) {
                self::assertSame('person data stays per customer: ' . $field, $e->getMessage());
            }
        }
        self::assertSame(0, (int) self::$db->query("select count(*) from observations where entity_id = $id")->fetchColumn());
    }

    public function test_a_field_naming_a_person_is_refused_by_token_even_unflagged(): void
    {
        $g = $this->store();
        $id = $g->entityFor('company', ['domain:i-' . uniqid()]);
        $c = self::contract(['ceo_name' => 'text', 'contact_email' => 'email', '  Founder ' => 'text', 'Managing Director' => 'text']);
        foreach (['ceo_name', 'contact_email', '  Founder ', 'Managing Director'] as $field) {
            try {
                $g->observe($c, $id, $field, 'x', 'https://s.example/', sha1('x'), 5, 'm', 1.0);
                self::fail('expected refusal for ' . $field);
            } catch (\DomainException) {
                self::assertTrue(true);
            }
        }
    }

    public function test_a_field_outside_the_contract_is_refused(): void
    {
        $g = $this->store();
        $id = $g->entityFor('company', ['domain:o-' . uniqid()]);
        $this->expectException(\DomainException::class);
        $this->expectExceptionMessage('not a column of the contract: nickname');
        $g->observe(self::contract(), $id, 'nickname', 'x', 'https://s.example/', sha1('x'), 5, 'm', 1.0);
    }

    public function test_latest_returns_the_newest_value_per_field_with_its_source(): void
    {
        $g = $this->store();
        $id = $g->entityFor('company', ['domain:j-' . uniqid()]);
        $this->obs($g, $id, 'city', 'Old', 100, 'https://old.example/');
        $this->obs($g, $id, 'city', 'New', 200, 'https://new.example/');
        $this->obs($g, $id, 'size', 'tie-first', 300);
        $this->obs($g, $id, 'size', 'tie-second', 300);
        $l = $g->latest($id);
        self::assertSame(['value' => 'New', 'source_url' => 'https://new.example/', 'fetched_at' => 200], $l['city']);
        self::assertSame('tie-second', $l['size']['value']);
        self::assertSame([], $g->latest(999999999));
    }

    public function test_a_graph_with_no_person_field_list_is_refused_at_construction(): void
    {
        $this->expectException(\LogicException::class);
        new GraphStore(self::$db, new PersonGuard([]));
    }

    public function test_a_key_inserted_by_another_writer_meanwhile_returns_that_entity(): void
    {
        $key = 'domain:race-' . uniqid();
        $other = \App\Lib\Engine\Store\Db::connect(self::$dbName);
        $theirs = 0;
        $g = new class (self::$db, $other, $key, $theirs) extends GraphStore {
            private bool $done = false;

            public function __construct(\PDO $db, private \PDO $other, private string $key, private int &$theirs)
            {
                parent::__construct($db);
            }

            protected function afterLookup(): void
            {
                if ($this->done) {
                    return;
                }
                $this->done = true;
                $this->other->exec("INSERT INTO entities (kind, created_at) VALUES ('company', 1)");
                $this->theirs = (int) $this->other->lastInsertId();
                $this->other->exec("INSERT INTO entity_keys (entity_id, hard_key) VALUES ({$this->theirs}, '{$this->key}')");
            }
        };
        $got = $g->entityFor('company', [$key]);
        self::assertGreaterThan(0, $theirs);
        self::assertSame($theirs, $got);
        self::assertSame(1, (int) self::$db->query("select count(*) from entity_keys where hard_key = '$key'")->fetchColumn());
    }
}

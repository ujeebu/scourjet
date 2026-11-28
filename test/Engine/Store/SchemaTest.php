<?php

declare(strict_types=1);

namespace App\Test\Engine\Store;

use App\Lib\Engine\Store\Schema;

final class SchemaTest extends DbTestCase
{
    private function tables(): array
    {
        return self::$db->query("select tablename from pg_tables where schemaname = 'public' order by tablename")->fetchAll(\PDO::FETCH_COLUMN);
    }

    public function test_migrate_twice_is_idempotent(): void
    {
        Schema::migrate(self::$db);
        $first = $this->tables();
        Schema::migrate(self::$db);
        self::assertSame($first, $this->tables());
        self::assertSame(1, (int) self::$db->query('select count(*) from schema_version')->fetchColumn());
    }

    public function test_a_database_of_an_older_version_gets_the_new_tables_and_its_version(): void
    {
        self::$db->exec('DROP TABLE source_map');
        self::$db->exec('UPDATE schema_version SET version = 1');
        Schema::migrate(self::$db);
        self::assertContains('source_map', $this->tables());
        self::assertSame([Schema::VERSION], array_map('intval', self::$db->query('select version from schema_version')->fetchAll(\PDO::FETCH_COLUMN)));
        self::assertSame(2, Schema::VERSION);
    }

    public function test_every_table_of_the_brief_exists(): void
    {
        $want = ['entities', 'entity_keys', 'extractors', 'host_facts', 'model_routes', 'observations', 'price_snapshots', 'relations', 'schema_version', 'source_map', 'source_stats'];
        $got = $this->tables();
        sort($got);
        self::assertSame($want, $got);
    }

    public function test_the_database_is_utf8_and_compares_keys_byte_for_byte(): void
    {
        $r = self::$db->query('select pg_encoding_to_char(encoding) as enc, datcollate from pg_database where datname = current_database()')->fetch();
        self::assertSame(['enc' => 'UTF8', 'datcollate' => 'C'], $r);
        // keys that differ only by case or accent stay two keys
        $ins = self::$db->prepare('insert into entity_keys (entity_id, hard_key) values (?, ?)');
        foreach (['domain:cafe.test', 'domain:Cafe.test', 'domain:café.test'] as $i => $k) {
            $ins->execute([$i + 1, $k]);
        }
        $keys = self::$db->query("select hard_key from entity_keys where hard_key in ('domain:cafe.test', 'domain:Cafe.test', 'domain:café.test') order by hard_key")->fetchAll(\PDO::FETCH_COLUMN);
        self::assertSame(['domain:Cafe.test', 'domain:cafe.test', 'domain:café.test'], $keys, 'byte order: upper case first, the accent last');
        self::$db->exec("delete from entity_keys where hard_key in ('domain:cafe.test', 'domain:Cafe.test', 'domain:café.test')");
    }

    public function test_json_columns_are_jsonb(): void
    {
        $st = self::$db->query("select table_name || '.' || column_name, data_type from information_schema.columns where table_schema = 'public' and data_type like 'json%' order by 1");
        self::assertSame(['extractors.program' => 'jsonb', 'host_facts.facts' => 'jsonb', 'price_snapshots.body' => 'jsonb'], $st->fetchAll(\PDO::FETCH_KEY_PAIR));
    }

    public function test_the_indexes_are_kept(): void
    {
        $got = self::$db->query("select indexname from pg_indexes where schemaname = 'public' and (indexname like 'ix\\_%' or indexname = 'uq_hard_key') order by indexname")->fetchAll(\PDO::FETCH_COLUMN);
        self::assertSame(['ix_entity_keys_entity', 'ix_extractors_host', 'ix_observations_entity_field', 'ix_relations_from', 'ix_relations_to', 'ix_source_map_host', 'uq_hard_key'], $got);
    }
}

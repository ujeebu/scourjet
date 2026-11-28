<?php

declare(strict_types=1);

namespace App\Test\Engine\Contract;

use App\Lib\Engine\Contract\ColumnSpec;
use App\Lib\Engine\Contract\PersonGuard;
use PHPUnit\Framework\TestCase;

final class PersonGuardTest extends TestCase
{
    public function test_a_field_naming_a_person_matches_by_token_whatever_its_case_or_spelling(): void
    {
        $g = PersonGuard::default();
        foreach (['ceo', 'ceo_name', 'CEO name', 'ceoName', 'managing director', 'contact_email', 'contact-person', ' Founder ', 'daglig_leder'] as $f) {
            $this->assertTrue($g->namesPerson($f), $f);
        }
        foreach (['name', 'company_name', 'phone', 'email', 'website', 'site_contacts', 'ceox', 'directory_url'] as $f) {
            $this->assertFalse($g->namesPerson($f), $f);
        }
    }

    public function test_a_column_is_about_a_person_by_type_by_flag_or_by_name(): void
    {
        $g = PersonGuard::default();
        $this->assertTrue($g->isPersonColumn(new ColumnSpec('who', 'person', false)));
        $this->assertTrue($g->isPersonColumn(new ColumnSpec('title', ' Role', false)));
        $this->assertTrue($g->isPersonColumn(new ColumnSpec('profile', 'url', false, person: true)));
        $this->assertTrue($g->isPersonColumn(new ColumnSpec('ceo_linkedin', 'url', false)));
        $this->assertFalse($g->isPersonColumn(new ColumnSpec('website', 'url', false)));
    }

    public function test_an_empty_name_list_is_refused_so_the_guard_never_fails_open(): void
    {
        $this->expectException(\LogicException::class);
        new PersonGuard(['  ', '']);
    }

    public function test_the_default_guard_needs_no_database_at_all(): void
    {
        // A PHP with no ini at all (so no PDO driver, only mbstring added), pointed at a closed port and a storage
        // with no settings file: the guard still comes from db.json and still refuses a person field.
        $root = dirname(__DIR__, 3);
        $code = 'require ' . var_export($root . '/vendor/autoload.php', true) . ';'
            . '$g = App\\Lib\\Engine\\Contract\\PersonGuard::default();'
            . 'echo "\\n", json_encode(["pdo" => class_exists("PDO", false), "ceo_name" => $g->namesPerson("ceo_name"), "city" => $g->namesPerson("city")]);';
        $env = ['PATH' => (string) getenv('PATH'), 'SCOURJET_V2_DB_HOST' => '127.0.0.1', 'SCOURJET_V2_DB_PORT' => '1', 'SCOURJET_STORAGE' => sys_get_temp_dir() . '/no-such-storage'];
        $p = proc_open([PHP_BINARY, '-n', '-d', 'extension=mbstring', '-d', 'display_startup_errors=0', '-r', $code], [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $root,
            \App\Lib\Net\NoNetwork::childEnv($env));
        $this->assertIsResource($p);
        $out = (string) stream_get_contents($pipes[1]);
        $err = (string) stream_get_contents($pipes[2]);
        $this->assertSame(0, proc_close($p), $err . $out);
        $lines = preg_split('/\R/', trim($out)) ?: [];
        $got = json_decode((string) end($lines), true);
        $this->assertSame(['ceo_name' => true, 'city' => false], ['ceo_name' => $got['ceo_name'] ?? null, 'city' => $got['city'] ?? null], $out . $err);
        if (is_file(rtrim((string) ini_get('extension_dir'), '/') . '/pdo.so')) {
            // PDO is a shared extension here, so the child (no ini) had none: no connection could have been opened
            $this->assertFalse($got['pdo']);
        }
    }
}

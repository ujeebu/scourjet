<?php
namespace Test\Service;

use App\Lib\Harvester\Domain\{DatasetRow, WorkspaceContext};
use App\Lib\Harvester\Repository\File\FileRowRepository;
use App\Lib\Harvester\Service\RunServiceFactory;
use App\Lib\Settings\SettingsStore;
use App\Test\Production\TempDir;
use PHPUnit\Framework\TestCase;

/**
 * What an export points to must be the page that holds the row's values (an integrity rule): its source_url is the page
 * behind most of the row's exported values, on a tie the one holding the identity and the most contact columns, never a
 * listing that holds none of them. Before, it was the row's first source: the comparison study's P1 v2 exported 21 rows
 * whose phone or website was read on the dentist's profile page with the listing as source_url, so the judge found
 * neither there. Per-value sources are optional columns (<column>_source), off unless the workspace's setting says so.
 */
final class ExportSourcePageTest extends TestCase
{
    private string $dir;

    private const LISTING = 'https://www.docexpress.ma/medecin/Dentist/casablanca';
    private const PROFILE_A = 'https://www.docexpress.ma/profil-medecin/chirurgien-dentiste/casablanca/dr-a';
    private const PROFILE_B = 'https://www.docexpress.ma/profil-medecin/chirurgien-dentiste/casablanca/dr-b';
    private const PROFILE_C = 'https://www.docexpress.ma/profil-medecin/chirurgien-dentiste/casablanca/dr-c';

    protected function setUp(): void { $this->dir = TempDir::make('sj_export_src_'); }

    protected function tearDown(): void { TempDir::remove($this->dir, 'sj_export_src_'); }

    private static function at(string $url, string $value): array
    {
        return ['value' => $value, 'url' => $url, 'host' => (string) parse_url($url, PHP_URL_HOST), 'at' => '2026-11-20T11:20:00Z'];
    }

    /** @return array{\App\Lib\Harvester\Service\RunService, string} */
    private function seeded(): array
    {
        $svc = RunServiceFactory::fileBacked($this->dir, null, null, false);
        $ds = $svc->createCustomDataset(WorkspaceContext::default(), 'dentists in Casablanca', [
            ['name' => 'name', 'type' => 'string', 'required' => true, 'role' => 'identity'],
            ['name' => 'phone', 'type' => 'phone', 'role' => 'contact'],
            ['name' => 'address', 'type' => 'string', 'role' => 'contact'],
            ['name' => 'website', 'type' => 'url', 'role' => 'meta'],
        ]);
        $listing = ['host' => 'www.docexpress.ma', 'url' => self::LISTING];
        $rows = new FileRowRepository($this->dir . '/rows');
        // Its phone came from its profile page; the listing showed only its name.
        $rows->save(new DatasetRow('r1', $ds->id, 1, ['name' => 'Dr A', 'phone' => '+212522000001'], $listing, [], 80, 'ok', null, 'a',
            ['name' => [self::at(self::LISTING, 'Dr A'), self::at(self::PROFILE_A, 'Dr A')], 'phone' => [self::at(self::PROFILE_A, '+212522000001')]], [$listing]));
        // A tie, two values each: the listing holds its phone and website, the profile its name and address: the page
        // with the identity and the most contact columns is the profile.
        $rows->save(new DatasetRow('r2', $ds->id, 1, ['name' => 'Dr B', 'phone' => '+212522000002', 'address' => '1 bd Test', 'website' => 'https://dr-b.test'], $listing, [], 80, 'ok', null, 'b',
            ['name' => [self::at(self::PROFILE_B, 'Dr B')], 'address' => [self::at(self::PROFILE_B, '1 bd Test')],
             'phone' => [self::at(self::LISTING, '+212522000002')], 'website' => [self::at(self::LISTING, 'https://dr-b.test')]], [$listing]));
        // The listing it was found on holds none of its values (read elsewhere afterwards): never its source_url.
        $rows->save(new DatasetRow('r3', $ds->id, 1, ['name' => 'Dr C', 'address' => '3 bd Test'], $listing, [], 80, 'ok', null, 'c',
            ['name' => [self::at(self::PROFILE_C, 'Dr C')], 'address' => [self::at(self::PROFILE_C, '3 bd Test')]], [$listing]));
        // A row with no per-value sources (stored before they were kept): its own source, as before.
        $rows->save(new DatasetRow('r4', $ds->id, 1, ['name' => 'Dr D'], ['host' => 'd.ma', 'url' => 'https://d.ma/dr-d'], [], 80, 'ok', null, 'd'));
        return [$svc, $ds->id];
    }

    /** @return array<string, array<string, string>> name => column => value */
    private static function byName(array $table): array
    {
        $out = [];
        foreach ($table['rows'] as $r) { $c = array_combine($table['header'], $r); $out[$c['name']] = $c; }
        return $out;
    }

    public function test_the_source_url_is_the_page_that_holds_the_rows_values(): void
    {
        [$svc, $id] = $this->seeded();
        $table = $svc->exportTable($id);
        $this->assertSame(['name', 'phone', 'address', 'website', 'source_host', 'source_url'], $table['header'], 'no per-value columns unless the setting says so');
        $rows = self::byName($table);
        $this->assertSame(self::PROFILE_A, $rows['Dr A']['source_url'], 'the profile page holds its name and its phone; the listing only its name');
        $this->assertSame('www.docexpress.ma', $rows['Dr A']['source_host']);
        $this->assertSame(self::PROFILE_B, $rows['Dr B']['source_url'], 'a tie: the page with the identity and the most contact columns');
        $this->assertSame(self::PROFILE_C, $rows['Dr C']['source_url'], 'never a listing that holds none of its values');
        $this->assertSame('https://d.ma/dr-d', $rows['Dr D']['source_url'], 'no per-value sources: its own source, as before');
    }

    public function test_the_csv_file_points_to_the_same_pages(): void
    {
        [$svc, $id] = $this->seeded();
        $svc->export($id, 'csv', ['path' => $this->dir . '/out.csv']);
        $csv = array_map(static fn(string $l): array => str_getcsv($l, ',', '"', ''), array_filter(explode("\n", (string) file_get_contents($this->dir . '/out.csv')), 'strlen'));
        $header = array_map(static fn(string $h): string => trim($h, "\u{FEFF}"), array_shift($csv));
        $urls = [];
        foreach ($csv as $r) { $c = array_combine($header, $r); $urls[$c['name']] = $c['source_url']; }
        $this->assertSame([self::PROFILE_A, self::PROFILE_B, self::PROFILE_C, 'https://d.ma/dr-d'], [$urls['Dr A'], $urls['Dr B'], $urls['Dr C'], $urls['Dr D']]);
    }

    public function test_per_value_sources_are_columns_of_their_own_when_the_setting_is_on(): void
    {
        [$svc, $id] = $this->seeded();
        (new SettingsStore($this->dir))->save('default', ['export' => ['value_sources' => true]]);
        $table = $svc->exportTable($id);
        $this->assertSame(['name', 'phone', 'address', 'website', 'source_host', 'source_url', 'name_source', 'phone_source', 'address_source', 'website_source'], $table['header']);
        $rows = self::byName($table);
        $this->assertSame([self::PROFILE_A, self::PROFILE_A, '', ''], [$rows['Dr A']['name_source'], $rows['Dr A']['phone_source'], $rows['Dr A']['address_source'], $rows['Dr A']['website_source']],
            'each value\'s own page: the row\'s page when it holds the value, else the value\'s first source; empty for an empty cell');
        $this->assertSame(self::LISTING, $rows['Dr B']['phone_source']);
        $this->assertSame(self::LISTING, $rows['Dr B']['website_source']);
        $this->assertSame('', $rows['Dr D']['name_source'], 'a value with no recorded source has none');
        $svc->export($id, 'csv', ['path' => $this->dir . '/out.csv']);
        $first = strtok((string) file_get_contents($this->dir . '/out.csv'), "\n");
        $this->assertStringContainsString('phone_source', (string) $first, 'the csv file has them too');
    }
}

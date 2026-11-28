<?php
namespace Test\Service;

use App\Lib\Harvester\Attribution\SharedPhones;
use App\Lib\Harvester\Domain\{DatasetRow, WorkspaceContext};
use App\Lib\Harvester\Entity\{FillStore, Normalizer};
use App\Lib\Harvester\Feedback\LabelStore;
use App\Lib\Harvester\Repository\File\FileRowRepository;
use App\Lib\Harvester\Service\{RunService, RunServiceFactory, Workbook};
use App\Test\Production\TempDir;
use PHPUnit\Framework\TestCase;

/**
 * A dataset stored before release 62 is cleaned by its next pass's end (SharedPhones::sweep on its stored rows): its
 * export (table, csv) and its workbook then show a phone a listing gave three distinct agencies removed, the stored rows
 * changed. Until then they show the stored rows as they are. A row the person keeps afterwards has no phone, nor does
 * its label. Made-up names, the live check's shape, a valid shared number.
 */
final class SharedPhonesExportTest extends TestCase
{
    private string $dir;

    private const LISTING = 'https://www.agency-listing.example/web-agencies/france';
    private const SHARED = '+33153055611';

    protected function setUp(): void { $this->dir = TempDir::make('sj_shared_phones_'); }

    protected function tearDown(): void { TempDir::remove($this->dir, 'sj_shared_phones_'); }

    /** @return array{RunService, string} */
    private function seeded(): array
    {
        $svc = RunServiceFactory::fileBacked($this->dir, null, null, false);
        $ds = $svc->createCustomDataset(WorkspaceContext::default(), 'web agencies in France', [
            ['name' => 'name', 'type' => 'string', 'required' => true, 'role' => 'identity'],
            ['name' => 'website', 'type' => 'url', 'role' => 'meta'],
            ['name' => 'phone', 'type' => 'phone', 'role' => 'contact', 'validator' => 'phone:FR'],
        ]);
        $listing = ['host' => 'www.agency-listing.example', 'url' => self::LISTING];
        $repo = new FileRowRepository($this->dir . '/rows');
        $n = 0;
        foreach (['Hello Pomelo' => self::SHARED, 'NetDevices' => self::SHARED, 'Creatiwity' => self::SHARED, 'Studio Nord' => '+33187200019'] as $name => $phone) {
            $n++;
            $profile = 'https://www.agency-listing.example/agency/' . $n;
            $repo->save(new DatasetRow("r$n", $ds->id, 1, ['name' => $name, 'phone' => $phone], $listing, [], 80, 'pending', null, "k$n",
                ['name' => [['value' => $name, 'host' => $listing['host'], 'url' => self::LISTING, 'at' => 'x']],
                 'phone' => [['value' => $phone, 'host' => $listing['host'], 'url' => $profile, 'at' => 'x', 'flags' => ['shared']]]], [$listing + ['at' => 'x']]));
        }
        return [$svc, $ds->id];
    }

    /** The dataset's stored rows as a pass's fill store holds them (every row, each change under the row's lock). */
    private static function store(RunService $svc, string $id): FillStore
    {
        return new class($svc, $id) implements FillStore {
            public function __construct(private RunService $svc, private string $id) {}
            public function schema(): array { return $this->svc->getDataset($this->id)->schema; }
            public function objective(): string { return ''; }
            public function constraints(): array { return []; }
            public function rows(): array { return $this->svc->rows($this->id, ['includeCut' => true]); }
            public function allRows(): array { return $this->svc->rows($this->id, ['includeCut' => true]); }
            public function normalizer(): Normalizer { return new Normalizer(['FR']); }
            public function attemptKey(): string { return 'search'; }
            public function update(string $rowId, callable $change): ?DatasetRow { return $this->svc->updateRow($this->id, $rowId, $change); }
        };
    }

    /** @return array<string,string> name => phone cell */
    private static function phones(array $table): array
    {
        $out = [];
        foreach ($table['rows'] as $r) { $c = array_combine($table['header'], $r); $out[$c['name']] = $c['phone']; }
        return $out;
    }

    public function test_the_export_of_an_existing_dataset_shows_the_shared_phone_removed_once_a_pass_has_ended(): void
    {
        [$svc, $id] = $this->seeded();
        $this->assertSame(self::SHARED, self::phones($svc->exportTable($id))['Hello Pomelo'], 'before its next pass: the stored rows as they are');

        SharedPhones::sweep(self::store($svc, $id), 'France');

        $this->assertSame(['Hello Pomelo' => '', 'NetDevices' => '', 'Creatiwity' => '', 'Studio Nord' => '+33187200019'], self::phones($svc->exportTable($id)));
        $svc->export($id, 'csv', ['path' => $this->dir . '/out.csv']);
        $csv = (string) file_get_contents($this->dir . '/out.csv');
        $this->assertStringNotContainsString('+33153055611', $csv, 'nor the csv file');
        $this->assertStringContainsString('+33187200019', $csv);
        $grid = [];
        foreach ((new Workbook($svc))->snapshot($id)['rows'] as $r) { $grid[(string) ($r->fields['name'] ?? '')] = (string) ($r->fields['phone'] ?? ''); }
        $this->assertSame('', $grid['Hello Pomelo'], 'nor the workbook');
        $stored = [];
        foreach ($svc->rows($id) as $r) { $stored[(string) $r->fields['name']] = $r; }
        $this->assertArrayNotHasKey('phone', $stored['Hello Pomelo']->fields, 'the stored row itself');
        $this->assertSame(SharedPhones::REASON, $stored['Hello Pomelo']->notes['attribution'][0]['reason'] ?? null);
    }

    public function test_keeping_a_row_the_sweep_took_the_phone_out_of_keeps_it_without_one(): void
    {
        [$svc, $id] = $this->seeded();
        SharedPhones::sweep(self::store($svc, $id), 'France');

        $svc->markRows($id, ['r1'], 'keep', [], [], 'alice');

        $row = null;
        foreach ($svc->rows($id) as $r) { if ($r->id === 'r1') { $row = $r; } }
        $this->assertSame('kept', $row?->reviewState);
        $this->assertArrayNotHasKey('phone', $row->fields, 'the kept row has no phone');
        $labels = array_values(array_filter((new LabelStore($this->dir . '/labels'))->current('default'), static fn(array $l): bool => ($l['row'] ?? '') === 'r1'));
        $this->assertCount(1, $labels);
        $this->assertArrayNotHasKey('phone', (array) ($labels[0]['fields'] ?? []), 'nor its label');
        $this->assertSame([], SharedPhones::sweep(self::store($svc, $id), 'France')['rows'], 'a later pass end changes nothing more');
    }
}

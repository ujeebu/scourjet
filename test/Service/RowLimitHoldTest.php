<?php
namespace Test\Service;

use App\Lib\Harvester\Domain\{Dataset, DatasetRow, WorkspaceContext};
use App\Lib\Harvester\Repository\File\FileRowRepository;
use App\Lib\Harvester\Service\{RelevanceCuts, RunService, RunServiceFactory};
use PHPUnit\Framework\TestCase;

/**
 * At a pass end at most the search's max_rows rows are results, the most complete; the others are
 * held as leads (cut reversibly, not exported) and come back once they rank among the results.
 * Made-up rows.
 */
final class RowLimitHoldTest extends TestCase
{
    private string $dir;
    private RunService $svc;
    private FileRowRepository $repo;
    private string $ds;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/sj_rowlimit_' . bin2hex(random_bytes(4));
        mkdir($this->dir, 0777, true);
        $this->svc = RunServiceFactory::fileBacked($this->dir);
        $this->repo = new FileRowRepository($this->dir . '/rows');
        $this->ds = $this->svc->createCustomDataset(WorkspaceContext::default(), 'Find recycling startups with their city and founding year', [
            ['name' => 'name', 'type' => 'string', 'required' => true, 'role' => 'identity'],
            ['name' => 'city', 'type' => 'string'],
            ['name' => 'founding_year', 'type' => 'number'],
            ['name' => 'website', 'type' => 'url', 'role' => 'contact'],
        ], ['mode' => 'search'])->id;
        (new \ReflectionProperty($this->svc, 'records'))->getValue($this->svc)->patch($this->ds,
            static fn(Dataset $d): array => ['search' => ['id' => 's1', 'limits' => ['max_rows' => 2]]]);
    }

    protected function tearDown(): void
    {
        exec('rm -rf ' . escapeshellarg($this->dir));
    }

    private function row(string $id, array $fields, string $state = 'pending', string $seenOn = 'https://list.test/startups'): void
    {
        $seen = ['host' => (string) parse_url($seenOn, PHP_URL_HOST), 'url' => $seenOn, 'at' => '2026-11-10T09:00:00Z'];
        $fields = ['name' => "Startup $id", 'website' => "https://$id.test"] + $fields;
        $this->repo->saveWithNextRev(new DatasetRow($id, $this->ds, 1, $fields, $seen, [], 50, $state, null, 'name:' . $id, [], [$seen]));
    }

    public function test_of_rows_equally_complete_one_confirmed_on_its_own_site_outranks_ones_known_only_from_third_parties(): void
    {
        // Found first, both only on a document-sharing host and a data reseller; the third on its own site (its website's host).
        $this->row('a1', ['city' => 'Porto'], 'pending', 'https://docs-share.test/document/1/list');
        $this->row('a2', ['city' => 'Braga'], 'pending', 'https://data-resale.test/companies/2');
        $this->row('a3', ['city' => 'Faro'], 'pending', 'https://www.a3.test/about');
        // More complete still wins over less complete, wherever it was found.
        $this->row('a4', ['city' => 'Lisbon', 'founding_year' => '2020'], 'pending', 'https://docs-share.test/document/4/list');
        $this->svc->applyRelevance($this->ds);
        $this->assertSame(['a1' => 'cut', 'a2' => 'cut', 'a3' => 'pending', 'a4' => 'pending'], $this->states());
    }

    public function test_a_row_is_confirmed_on_its_own_site_by_a_source_on_its_websites_host_or_its_own_page_never_by_a_profile(): void
    {
        $schema = [['name' => 'name', 'type' => 'string', 'role' => 'identity'], ['name' => 'website', 'type' => 'url', 'role' => 'contact']];
        $seen = static fn(string $u): array => ['host' => (string) parse_url($u, PHP_URL_HOST), 'url' => $u];
        $row = static fn(array $f, array $sources, array $fieldSources = []): DatasetRow => new DatasetRow('x', 'd', 1, ['name' => 'Ribeiro Audit'] + $f, $sources[0] ?? [], [], 50, 'pending', null, 'k', $fieldSources, $sources);
        $this->assertTrue(\App\Lib\Harvester\Service\KeptRows::onOwnSite($row(['website' => 'https://ribeiro-audit.test'], [$seen('https://www.ribeiro-audit.test/contact')]), $schema));
        $this->assertTrue(\App\Lib\Harvester\Service\KeptRows::onOwnSite($row(['website' => 'https://ribeiro-audit.test'], [$seen('https://list.test/a')],
            ['website' => [['value' => 'https://ribeiro-audit.test', 'url' => 'https://ribeiro-audit.test/']]]), $schema), 'a value read on its own site');
        $this->assertFalse(\App\Lib\Harvester\Service\KeptRows::onOwnSite($row(['website' => 'https://ribeiro-audit.test'], [$seen('https://docs-share.test/document/1')]), $schema));
        $this->assertFalse(\App\Lib\Harvester\Service\KeptRows::onOwnSite($row(['website' => 'https://www.facebook.com/ribeiroaudit'], [$seen('https://www.facebook.com/ribeiroaudit')]), $schema), 'a social profile is no own site');
        $this->assertFalse(\App\Lib\Harvester\Service\KeptRows::onOwnSite($row([], [$seen('https://ribeiro-audit.test/')]), $schema), 'no website: unknown, not confirmed');
    }

    /** @return array<string, string> row id => its review state */
    private function states(): array
    {
        $out = [];
        foreach ($this->repo->forDataset($this->ds) as $r) { $out[$r->id] = $r->reviewState; }
        ksort($out);
        return $out;
    }

    public function test_only_the_most_complete_rows_up_to_the_limit_are_results_the_others_wait_as_leads(): void
    {
        $this->row('a1', []);
        $this->row('a2', ['city' => 'Porto', 'founding_year' => '2019']);
        $this->row('a3', ['city' => 'Faro']);
        $this->row('a4', []);
        $this->svc->applyRelevance($this->ds);

        $this->assertSame(['a1' => 'cut', 'a2' => 'pending', 'a3' => 'pending', 'a4' => 'cut'], $this->states());
        $held = array_values(array_filter($this->repo->forDataset($this->ds), static fn(DatasetRow $r): bool => RelevanceCuts::heldOverLimit($r)));
        $this->assertCount(2, $held);
        $this->assertSame(RelevanceCuts::HELD, $held[0]->reviewReason);
        $leads = array_column((array) ($this->svc->getDataset($this->ds)->stats['leads']['items'] ?? []), 'name');
        $this->assertSame(['Startup a1', 'Startup a4'], $leads);
        $this->assertCount(2, $this->svc->exportRows($this->ds), 'held rows are not exported');
    }

    public function test_a_held_row_that_fills_comes_back_and_the_least_complete_waits_instead(): void
    {
        $this->row('a1', []);
        $this->row('a2', ['city' => 'Porto', 'founding_year' => '2019']);
        $this->row('a3', ['city' => 'Faro']);
        $this->svc->applyRelevance($this->ds);
        $this->assertSame('cut', $this->states()['a1']);

        $a1 = array_values(array_filter($this->repo->forDataset($this->ds), static fn(DatasetRow $r): bool => $r->id === 'a1'))[0];
        $this->repo->saveWithNextRev($a1->with(['fields' => $a1->fields + ['city' => 'Lisbon', 'founding_year' => '2020']]));
        $this->svc->applyRelevance($this->ds);

        $this->assertSame(['a1' => 'pending', 'a2' => 'pending', 'a3' => 'cut'], $this->states());
    }

    /**
     * A row stored after the row target was met on a page already read (the parked keep_accepted_rows: source.past_target) and
     * held over the row limit waits unfilled: no fill reads its page while it is not a result. Once it ranks among the results
     * it is filled as any result. A row held that was found before the target is filled as before.
     */
    public function test_a_held_row_stored_past_the_target_waits_unfilled_until_it_ranks_among_the_results(): void
    {
        $this->row('a1', ['city' => 'Porto', 'founding_year' => '2019']);
        $this->row('a2', ['city' => 'Faro']);
        $this->row('a3', []);
        $seen = ['host' => 'list.test', 'url' => 'https://list.test/startups', 'at' => '2026-11-10T09:00:00Z', \App\Lib\Harvester\Campaign\RowFates::PAST_TARGET => true];
        $this->repo->saveWithNextRev(new DatasetRow('a4', $this->ds, 1, ['name' => 'Startup a4', 'website' => 'https://a4.test', 'city' => 'Braga'], $seen, [], 50, 'pending', null, 'name:a4', [], [$seen]));
        $this->svc->applyRelevance($this->ds);
        $this->assertSame(['a1' => 'pending', 'a2' => 'pending', 'a3' => 'cut', 'a4' => 'cut'], $this->states());

        $fills = new \App\Lib\Harvester\Service\Engine\DatasetFillStore((new \ReflectionProperty($this->svc, 'records'))->getValue($this->svc),
            (new \ReflectionProperty($this->svc, 'rows'))->getValue($this->svc), $this->ds, 's1', static fn(): array => [], static fn(): bool => false,
            static function (): void {});
        $ids = static fn(): array => array_map(static fn(DatasetRow $r): string => $r->id, $fills->rows());
        $this->assertSame(['a1', 'a2', 'a3'], self::sorted($ids()), 'a3 held is filled as before; a4, stored past the target, waits unfilled');
        $a4 = array_values(array_filter($this->repo->forDataset($this->ds), static fn(DatasetRow $r): bool => $r->id === 'a4'))[0];
        $this->assertTrue(RelevanceCuts::waitsUnfilled($a4));
        $this->assertTrue(RelevanceCuts::waitsForFill($a4), 'still a lead that waits: merges treat it as one');

        // It ranks among the results once a result goes (the user cuts a2): a result, filled as any.
        $a2 = array_values(array_filter($this->repo->forDataset($this->ds), static fn(DatasetRow $r): bool => $r->id === 'a2'))[0];
        $this->repo->saveWithNextRev($a2->with(['reviewState' => 'cut', 'reviewReason' => 'not wanted']));
        $this->svc->applyRelevance($this->ds);
        $this->assertContains('a4', $ids());
    }

    /** @param list<string> $a @return list<string> */
    private static function sorted(array $a): array
    {
        sort($a);
        return $a;
    }

    public function test_a_row_the_user_kept_is_always_a_result_and_the_users_cuts_are_theirs(): void
    {
        $this->row('a1', ['city' => 'Porto', 'founding_year' => '2019']);
        $this->row('a2', [], 'kept');
        $this->row('a3', ['city' => 'Faro']);
        $this->row('a4', ['city' => 'Braga', 'founding_year' => '2018'], 'cut');
        $this->svc->applyRelevance($this->ds);

        $this->assertSame(['a1' => 'pending', 'a2' => 'kept', 'a3' => 'cut', 'a4' => 'cut'], $this->states());
        $a4 = array_values(array_filter($this->repo->forDataset($this->ds), static fn(DatasetRow $r): bool => $r->id === 'a4'))[0];
        $this->assertFalse(RelevanceCuts::heldOverLimit($a4), 'the user\'s own cut is never taken over');
    }
}

<?php
namespace Test\Service;

use App\Lib\Harvester\{ConfigSynthesizer, Planner};
use App\Lib\Harvester\Domain\{Dataset, DatasetRow};
use App\Lib\Harvester\Knowledge\RulesStore;
use App\Lib\Harvester\Llm\Llm;
use App\Lib\Harvester\Service\{KeptRows, PlannerPlanDrafter, ProductiveSources};
use PHPUnit\Framework\TestCase;

/**
 * A plan does not depend on luck (CS28): the drafter and the planner ask the model with its most
 * deterministic settings, are given what is known to work for this kind of entity (the hosts whose
 * rows were kept and confirmed for the same entity kind in earlier searches of this workspace),
 * and the plan gets those sources when the draft left them out. Made-up stores and answers.
 */
final class PlanStabilityTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/sj_planstab_' . bin2hex(random_bytes(4));
        mkdir($this->dir . '/knowledge', 0777, true);
    }

    protected function tearDown(): void
    {
        exec('rm -rf ' . escapeshellarg($this->dir));
    }

    /** A model that answers $out and keeps what it was asked. */
    private static function llm(array $out): Llm
    {
        return new class ($out) implements Llm {
            /** @var list<array{messages: array, opts: array}> */
            public array $asked = [];
            public function __construct(private readonly array $out) {}
            public function complete(array $messages, array $opts = []): string { $this->asked[] = ['messages' => $messages, 'opts' => $opts]; return ''; }
            public function extract(array $schema, array $messages, array $opts = []): array { $this->asked[] = ['messages' => $messages, 'opts' => $opts]; return $this->out; }
        };
    }

    private function rules(): RulesStore
    {
        return RulesStore::inStorage($this->dir);
    }

    public function test_the_drafter_and_the_planner_ask_with_the_most_deterministic_settings(): void
    {
        $llm = self::llm(['seed_queries' => ['a'], 'entity_type' => 'paper']);
        (new Planner($llm, 'm'))->plan(\App\Lib\Harvester\JobConfig::fromArray(['objective' => 'papers on batteries', 'schema' => [['name' => 'title', 'type' => 'string']]]));
        $this->assertSame(0.0, $llm->asked[0]['opts']['temperature'] ?? null, 'the planner');
        $llm = self::llm(['name' => 'x', 'schema' => [['name' => 'title', 'type' => 'string']], 'sources' => []]);
        (new ConfigSynthesizer($llm, 'm'))->synthesize('papers on batteries');
        $this->assertSame(0.0, $llm->asked[0]['opts']['temperature'] ?? null, 'the drafter');
    }

    public function test_a_host_is_known_productive_for_an_entity_kind_once_two_searches_confirmed_rows_from_it(): void
    {
        $rules = $this->rules();
        // One search: rows from the host confirmed on their own pages. Not yet: one search is no evidence.
        $rules->noteProductive('peer-reviewed paper', 's1', ['link.springer.test' => ['rows' => 2, 'confirmed' => 1]], ['studies']);
        $this->assertSame([], $rules->productiveFor('paper'));
        $rules->noteProductive('research paper', 's2', ['link.springer.test' => ['rows' => 5, 'confirmed' => 3], 'docs-share.test' => ['rows' => 9, 'confirmed' => 0]], ['papers', 'studies']);
        $rules->noteProductive('paper', 's3', ['docs-share.test' => ['rows' => 7, 'confirmed' => 0]]);
        $found = $rules->productiveFor('peer-reviewed paper', null, ['studies']);
        $this->assertSame(['link.springer.test'], array_column($found, 'host'), 'a host none of whose rows was ever confirmed is not one');
        $this->assertSame([2, 4, 7], [$found[0]['searches'], $found[0]['confirmed'], $found[0]['offered']]);
        // The same search noted again replaces its counts (a later pass of it), never adds a search.
        $rules->noteProductive('research paper', 's2', ['link.springer.test' => ['rows' => 6, 'confirmed' => 4]], ['papers']);
        $this->assertSame(2, $rules->productiveFor('paper')[0]['searches']);
        $this->assertSame(5, $rules->productiveFor('paper')[0]['confirmed']);
        $this->assertSame([], $rules->productiveFor('dentist'), 'another kind of entity');
        $this->assertSame([], $rules->productiveFor(''), 'no entity kind: nothing known');
        $rules->noteProductive('tech conference', 's4', ['events.test' => ['rows' => 3, 'confirmed' => 2]]);
        $rules->noteProductive('tech conference', 's5', ['events.test' => ['rows' => 3, 'confirmed' => 2]]);
        $this->assertSame([], $rules->productiveFor('climate tech startup'), 'sharing a word that is no head word is another kind');
        $this->assertSame(['events.test'], array_column($rules->productiveFor('conference'), 'host'));
    }

    public function test_a_host_counts_only_by_enough_rows_confirmed_on_their_own_pages_and_one_that_offered_many_and_confirmed_few_is_known_unproductive(): void
    {
        $rules = $this->rules();
        // The shapes the dry run on the real storage showed: a document-sharing host 27 rows 0 confirmed, a data reseller
        // 19 rows 2 confirmed, a list article 68 rows 1 confirmed, a project list 742 rows 0 confirmed; good hosts 7 of 8, 9 of 13.
        $rules->noteProductive('chartered accountant firm', 'a1', ['docs-share.test' => ['rows' => 27, 'confirmed' => 0], 'reseller.test' => ['rows' => 11, 'confirmed' => 1]]);
        $rules->noteProductive('chartered accountant firm', 'a2', ['docs-share.test' => ['rows' => 20, 'confirmed' => 0], 'reseller.test' => ['rows' => 8, 'confirmed' => 1]]);
        $rules->noteProductive('youtube channel', 'y1', ['list-article.test' => ['rows' => 68, 'confirmed' => 1], 'videos.test' => ['rows' => 3, 'confirmed' => 2]]);
        $rules->noteProductive('youtube channel', 'y2', ['list-article.test' => ['rows' => 5, 'confirmed' => 1], 'videos.test' => ['rows' => 6, 'confirmed' => 4]]);
        $rules->noteProductive('public tender', 't1', ['tenders.test' => ['rows' => 8, 'confirmed' => 7], 'projects.github.test' => ['rows' => 742, 'offered' => 742, 'confirmed' => 0]]);
        $rules->noteProductive('public tender', 't2', ['tenders.test' => ['rows' => 13, 'confirmed' => 9], 'projects.github.test' => ['rows' => 0, 'offered' => 30, 'confirmed' => 0]]);
        $this->assertSame([], $rules->productiveFor('chartered accountant firm'), 'a reseller confirmed in two searches, 2 of 19 rows: too few, too small a share');
        $this->assertSame(['videos.test'], array_column($rules->productiveFor('youtube channel'), 'host'), 'a list article confirmed in two searches, 2 of 73 rows: no');
        $this->assertSame(['tenders.test'], array_column($rules->productiveFor('public tender'), 'host'));
        $evidence = array_column($rules->productiveEvidence('public tender', [], ProductiveSources::policy()), null, 'host');
        $this->assertSame([false, 772, 0], [$evidence['projects.github.test']['productive'], $evidence['projects.github.test']['offered'], $evidence['projects.github.test']['confirmed']],
            'its rows offered and cut are kept as evidence: it is known as no productive source');
        $this->assertSame(['min_confirmed' => 3, 'min_share' => 0.3, 'max_added' => 3], ProductiveSources::policy(), 'harvester.yml productive_sources');
    }

    public function test_kinds_named_differently_are_one_kind_in_their_normal_form_or_through_their_entity_terms(): void
    {
        // The iphone canaries' three names of one kind: each is a "price listing" once its model words (a digit, a name) are past its last two words.
        foreach ([['retailer price listing', 'iPhone 17 Pro price listing'], ['iPhone 17 Pro price listing', 'product price listing'], ['retailer price listing', 'product price listing']] as [$a, $b]) {
            $this->assertTrue(RulesStore::sameKind($a, $b), "$a / $b");
        }
        $this->assertSame(['iphone', 'pro', 'price', 'listing'], RulesStore::kindWords('iPhone 17 Pro price listings'));
        $this->assertFalse(RulesStore::sameKind('job listing', 'price listing'), 'the same last word alone');
        $this->assertFalse(RulesStore::sameKind('climate tech startup', 'tech conference'));
        $this->assertTrue(RulesStore::sameKind('paper', 'peer-reviewed paper'), 'one word: the other\'s last');
        $this->assertFalse(RulesStore::sameKind('research paper', 'peer-reviewed paper'), 'no term in common');
        $this->assertTrue(RulesStore::sameKind('research paper', 'peer-reviewed paper', ['research papers', 'studies'], ['scholarly articles', 'studies']), 'a term in common');
        $this->assertTrue(RulesStore::sameKind('research paper', 'peer-reviewed paper', ['peer-reviewed papers'], []), 'one is a term of the other');
        $this->assertFalse(RulesStore::sameKind('research paper', 'peer-reviewed paper', ['papers'], ['papers']), 'only the head word they both end in says nothing');
        $this->assertFalse(RulesStore::sameKind('', 'paper'));
    }

    public function test_a_plan_gets_at_most_a_few_known_sources_and_never_one_whose_searches_were_on_another_subject(): void
    {
        $rules = $this->rules();
        foreach (['s1', 's2'] as $s) {
            $rules->noteProductive('paper', $s, ['link.springer.test' => ['rows' => 4, 'confirmed' => 4]], [], ['solid-state batteries', 'electrolytes', 'battery cells', 'lithium anodes']);
            $rules->noteProductive('paper', "m$s", ['medjournal.test' => ['rows' => 4, 'confirmed' => 4]], [], ['cardiology', 'heart failure', 'clinical trials', 'hypertension']);
            foreach (['a', 'b', 'c', 'd'] as $h) { $rules->noteProductive('paper', "$h$s", ["$h-press.test" => ['rows' => 4, 'confirmed' => 3]]); }
        }
        $known = $rules->productiveFor('paper', 10);
        $this->assertCount(6, $known);
        $kept = array_column(ProductiveSources::onSubject($known, 'Collect peer-reviewed papers on solid-state batteries published in 2026', []), 'host');
        $this->assertNotContains('medjournal.test', $kept, 'its searches were about another subject');
        $this->assertCount(3, $kept, 'at most max_added');
        $this->assertContains('link.springer.test', $kept);
        $this->assertCount(3, $rules->productiveFor('paper'), 'productiveFor gives at most max_added by default');
    }

    public function test_the_hosts_a_search_offered_rows_from_and_those_confirmed_on_their_own_pages_are_counted_from_its_rows(): void
    {
        $schema = [['name' => 'title', 'type' => 'string', 'role' => 'identity'], ['name' => 'year', 'type' => 'number'], ['name' => 'url', 'type' => 'url', 'role' => 'meta']];
        $row = static function (string $id, string $seen, array $also = [], string $state = 'pending', string $url = ''): DatasetRow {
            $s = ['host' => (string) parse_url($seen, PHP_URL_HOST), 'url' => $seen];
            $sources = [$s, ...array_map(static fn(string $u): array => ['host' => (string) parse_url($u, PHP_URL_HOST), 'url' => $u], $also)];
            return new DatasetRow($id, 'd', 1, ['title' => "Paper $id", 'year' => 2026, 'url' => $url], $s, [], 50, $state, null, $id, [], $sources);
        };
        $rows = [
            $row('a', 'https://www.list.test/p1', ['https://journal.test/a'], 'pending', 'https://journal.test/a'),   // read on its own page
            $row('b', 'https://list.test/p2', ['https://other-list.test/x']),       // only another third party lists it too: not confirmed
            $row('c', 'https://list.test/p3', [], 'cut'),                           // cut: offered, never confirmed
            $row('d', 'https://blog.test/x'),                                       // one row: not a source that lists entries
            $row('e', 'https://docs-share.test/1'), $row('f', 'https://docs-share.test/1'),   // never confirmed
        ];
        $this->assertSame(['list.test' => ['rows' => 2, 'offered' => 3, 'confirmed' => 1], 'docs-share.test' => ['rows' => 2, 'offered' => 2, 'confirmed' => 0]],
            ProductiveSources::ofRows($rows, $schema));
    }

    private function dataset(array $sources = []): Dataset
    {
        return self::ds('ds1', 'Collect peer-reviewed papers on solid-state batteries published in 2025 or 2026',
            [['name' => 'title', 'type' => 'string', 'role' => 'identity'], ['name' => 'year', 'type' => 'number']], $sources + ['entity_type' => 'peer-reviewed paper']);
    }

    private static function ds(string $id, string $objective, array $schema, array $sources): Dataset
    {
        return Dataset::fromArray(['id' => $id, 'workspaceId' => 'default', 'name' => 'n', 'templateKey' => '', 'objective' => $objective, 'schema' => $schema,
            'sources' => $sources, 'providers' => [], 'budget' => [], 'dedupKey' => [], 'output' => [], 'status' => 'draft', 'stats' => []]);
    }

    public function test_the_plan_gets_the_known_productive_sources_the_draft_left_out_and_the_planner_is_told_them(): void
    {
        $rules = $this->rules();
        foreach (['s1', 's2'] as $s) { $rules->noteProductive('paper', $s, ['link.springer.test' => ['rows' => 4, 'confirmed' => 2], 'pubs.chem.test' => ['rows' => 3, 'confirmed' => 1]]); }
        $llm = self::llm(['seed_queries' => ['solid-state battery papers 2025', 'site:pubs.chem.test solid-state electrolyte'], 'entity_type' => 'peer-reviewed paper']);
        $plan = (new PlannerPlanDrafter(new Planner($llm, 'm'), null, $rules))->draft($this->dataset());
        $this->assertSame(['site:link.springer.test solid-state battery papers 2025', 'solid-state battery papers 2025', 'site:pubs.chem.test solid-state electrolyte'], $plan['queries'],
            'the one left out is added first, from the plan\'s own first query; the one the draft has is not added again');
        $this->assertStringContainsString('link.springer.test', $llm->asked[0]['messages'][1]['content'], 'the planner is told what worked');

        // A source the dataset's own seeds or site searches name is in the draft already.
        $llm = self::llm(['seed_queries' => ['solid-state battery papers 2025'], 'entity_type' => 'peer-reviewed paper']);
        $plan = (new PlannerPlanDrafter(new Planner($llm, 'm'), null, $rules))->draft($this->dataset(['seed_urls' => ['https://link.springer.test/search?q=battery'], 'site_searches' => [['site' => 'pubs.chem.test', 'search' => ['q' => 'battery']]]]));
        $this->assertSame(['solid-state battery papers 2025'], $plan['queries']);

        // Nothing known for this kind of entity: the draft is left as it is.
        $llm = self::llm(['seed_queries' => ['dentists in Rabat'], 'entity_type' => 'dentist']);
        $plan = (new PlannerPlanDrafter(new Planner($llm, 'm'), null, $rules))->draft(self::ds('ds2', 'dentists in Rabat', [['name' => 'name', 'type' => 'string']], ['entity_type' => 'dentist']));
        $this->assertSame(['dentists in Rabat'], $plan['queries']);
    }

    public function test_a_pass_end_notes_the_hosts_its_search_kept_rows_from_for_its_kind_of_entity(): void
    {
        $exec = new class implements \App\Lib\Harvester\Service\RunExecutor {
            public function execute(Dataset $d, \App\Lib\Harvester\Domain\PlanVersion $p, callable $onEvent, callable $onRow): array
            {
                foreach (['a', 'b', 'c'] as $n) { $onRow(['title' => "Paper $n"], ['url' => "https://list.test/p/$n"]); }
                $onRow(['title' => 'Paper z'], ['url' => 'https://blog.test/z']);
                return ['credits' => 0.0, 'stopReason' => 'complete'];
            }
        };
        $svc = \App\Lib\Harvester\Service\RunServiceFactory::fileBacked($this->dir, null, $exec, false, new \App\Lib\Harvester\Repository\File\FileCancellationStore($this->dir . '/cancel'));
        $ds = $svc->createCustomDataset(\App\Lib\Harvester\Domain\WorkspaceContext::default(), 'papers on batteries', [['name' => 'title', 'type' => 'string', 'required' => true, 'role' => 'identity']],
            ['mode' => 'search', 'entity_type' => 'research paper']);
        $pv = new \App\Lib\Harvester\Domain\PlanVersion(bin2hex(random_bytes(8)), $ds->id, 1, 1, ['queries' => ['q']], \App\Lib\Harvester\Domain\PlanStatus::Draft, [], [], [], null, null);
        (new \App\Lib\Harvester\Repository\File\FilePlanVersionRepository($this->dir . '/plans'))->save($pv);
        $svc->approvePlan($pv->id);
        $svc->searchLoop()->begin($ds->id, ['max_passes' => 1]);
        $productive = (array) (json_decode((string) file_get_contents($this->dir . '/knowledge/rules.json'), true)['productive'] ?? []);
        $this->assertSame(['research paper'], array_keys($productive));
        $this->assertSame(['list.test'], array_keys($productive['research paper']), 'one row from a host is no listing');
        $counts = array_values($productive['research paper']['list.test'])[0];
        $this->assertSame([3, 3, 0], [$counts['rows'], $counts['offered'], $counts['confirmed']], 'counts only, no row: none confirmed on its own page');
        $this->assertSame(['papers', 'batteries'], (array) (json_decode((string) file_get_contents($this->dir . '/knowledge/rules.json'), true)['productive_subjects']['research paper'] ? array_values((array) json_decode((string) file_get_contents($this->dir . '/knowledge/rules.json'), true)['productive_subjects']['research paper'])[0] : []),
            'the words of its subject (the request\'s, no row)');
    }

    public function test_the_drafts_sources_get_the_known_productive_sources_it_left_out(): void
    {
        $rules = $this->rules();
        foreach (['s1', 's2'] as $s) { $rules->noteProductive('paper', $s, ['link.springer.test' => ['rows' => 4, 'confirmed' => 2]]); }
        $with = \App\Lib\Harvester\Service\ConfigDatasetSynthesizer::withKnownSources(['entity_type' => 'peer-reviewed paper', 'search_terms' => ['solid-state battery 2025', 'b']], $rules);
        $this->assertSame(['site:link.springer.test solid-state battery 2025', 'solid-state battery 2025', 'b'], $with['search_terms']);
        $named = ['entity_type' => 'paper', 'search_terms' => ['x'], 'seed_urls' => ['https://www.link.springer.test/search?q=x']];
        $this->assertSame($named, \App\Lib\Harvester\Service\ConfigDatasetSynthesizer::withKnownSources($named, $rules), 'named already');
        $other = ['entity_type' => 'dentist', 'search_terms' => ['x']];
        $this->assertSame($other, \App\Lib\Harvester\Service\ConfigDatasetSynthesizer::withKnownSources($other, $rules), 'nothing known for it');
    }

    public function test_the_drafter_is_told_the_known_productive_sources_of_the_kinds_its_request_names(): void
    {
        $rules = $this->rules();
        foreach (['s1', 's2'] as $s) { $rules->noteProductive('peer-reviewed paper', $s, ['link.springer.test' => ['rows' => 4, 'confirmed' => 2]]); }
        $text = \App\Lib\Harvester\Service\ConfigDatasetSynthesizer::productive($rules, 'Collect papers on sodium-ion batteries from 2026');
        $this->assertStringContainsString('link.springer.test', $text);
        $this->assertSame('', \App\Lib\Harvester\Service\ConfigDatasetSynthesizer::productive($rules, 'Collect dentists in Rabat'));
        $this->assertSame('', \App\Lib\Harvester\Service\ConfigDatasetSynthesizer::productive($rules, 'Collect peer-reviewed reviewers of battery journals'), 'a word that is not its head word');
        $this->assertSame('', \App\Lib\Harvester\Service\ConfigDatasetSynthesizer::productive(null, 'papers'));
    }
}

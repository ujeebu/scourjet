<?php
namespace Test\Service;

use App\Lib\Harvester\Domain\{Dataset, DatasetRow, WorkspaceContext};
use App\Lib\Harvester\Judge\KindCheck;
use App\Lib\Harvester\Llm\{ActiveLlmTape, FakeLlm, LlmAnswer, LlmCall, LlmTape};
use App\Lib\Harvester\Parked;
use App\Lib\Harvester\Repository\File\FileRowRepository;
use App\Lib\Harvester\Service\{RelevanceCuts, RunService, RunServiceFactory};
use PHPUnit\Framework\TestCase;

/**
 * The row-kind net (parked: kind_net): at a pass end the search's rows are checked together against
 * what one row is, and a row whose own values show another kind of thing is cut reversibly with the
 * reason the user sees. The tool evaluation's "Ujeebu competitors" pass (tool_policy, 2026-11-16) kept
 * 13 car models a web search found ("Peugeot 3008 - SUV, RM 138,000"): the page judge, told one row is
 * a competitor, passed them. Made-up rows, and the check's answers scripted through the run's tape (the
 * real KindCheck wiring, its purpose kind_check): no AI call is made.
 */
final class KindNetTest extends TestCase
{
    use \App\Test\Support\CommittedSwitches;

    private string $dir;
    private RunService $svc;
    private FileRowRepository $repo;
    private string $ds;
    private object $tape;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/sj_kindnet_' . bin2hex(random_bytes(4));
        mkdir($this->dir, 0777, true);
        $this->svc = RunServiceFactory::fileBacked($this->dir, new FakeLlm(), null, false);
        $this->repo = new FileRowRepository($this->dir . '/rows');
        $this->ds = $this->svc->createCustomDataset(WorkspaceContext::default(), 'Find competitors to Ujeebu with their company name, website, and what they offer', [
            ['name' => 'company', 'type' => 'string', 'required' => true, 'role' => 'identity'],
            ['name' => 'website', 'type' => 'url', 'role' => 'contact'],
            ['name' => 'what_they_offer', 'type' => 'string'],
        ], ['mode' => 'search', 'entity_type' => 'competitor'])->id;
        $this->tape = new class implements LlmTape {
            /** @var list<LlmCall> */
            public array $calls = [];
            /** @var list<array> */
            public array $answers = [];
            public function play(LlmCall $call, callable $live): LlmAnswer
            {
                $this->calls[] = $call;
                $a = array_shift($this->answers) ?? ['verdicts' => []];
                return new LlmAnswer((string) json_encode($a), $a, 1, 1, false);
            }
        };
        ActiveLlmTape::swap($this->tape);
        // The net's own tests run with it on whatever the suite's environment says (on as committed since 2026-11-17; a
        // SJ_PARKED_OFF=kind_net of the environment would turn it off): cleared, then on by name.
        $this->clearSwitches();
        putenv(Parked::ENV . '=kind_net');
    }

    protected function tearDown(): void
    {
        ActiveLlmTape::swap(null);
        putenv(Parked::ENV);
        $this->restoreSwitches();
        exec('rm -rf ' . escapeshellarg($this->dir));
    }

    private function row(string $id, array $fields, string $state = 'pending', ?string $reason = null, array $notes = [], bool $sourced = false): void
    {
        $seen = ['host' => 'list.test', 'url' => 'https://list.test/competitors', 'at' => '2026-11-16T19:56:00Z'];
        // $sourced: each value with its field source, as a pass stores it.
        $fieldSources = $sourced ? array_map(static fn($v): array => [['value' => $v] + $seen], $fields) : [];
        $this->repo->saveWithNextRev(new DatasetRow($id, $this->ds, 1, $fields, $seen, [], 50, $state, $reason, 'company:' . $id, $fieldSources, [$seen], notes: $notes));
    }

    /** The rows of the live pass, as checked: scraping APIs, car models, one the user kept, one they cut, one held over the row limit. */
    private function rows(): void
    {
        $this->row('crawleo', ['company' => 'Crawleo', 'what_they_offer' => 'Real-time web search and crawling API built for AI pipelines']);
        $this->row('peugeot', ['company' => 'Peugeot', 'what_they_offer' => 'Peugeot 3008 - SUV, RM 138,000 OTR Price']);
        $this->row('toyota', ['company' => 'Toyota', 'what_they_offer' => 'Toyota Corolla Cross - SUV'], 'kept');
        $this->row('mazda', ['company' => 'Mazda', 'what_they_offer' => 'CX-60'], 'cut', 'not a competitor');
        $this->row('mg', ['company' => 'MG', 'what_they_offer' => 'MG ZS EV - Electric SUV'], 'cut', RelevanceCuts::HELD, [RelevanceCuts::HELD_NOTE => ['cut' => true]]);
        $this->row('apify', ['company' => 'Apify', 'what_they_offer' => 'A marketplace of tools that get web data and automate']);
    }

    /** The verdicts, by the index each row has in the call (the rows checked, in the call's order). */
    private function answer(array $byName): void
    {
        $call = $this->pendingNames();
        $verdicts = [];
        foreach ($call as $i => $name) { if (isset($byName[$name])) { $verdicts[] = ['index' => $i] + $byName[$name]; } }
        $this->tape->answers[] = ['verdicts' => $verdicts];
    }

    /** The rows the check is asked about, in the order the storage lists them (as applyKind reads them). @return list<string> */
    private function pendingNames(): array
    {
        $out = [];
        foreach ($this->svc->rows($this->ds, ['includeCut' => true]) as $r) {
            if ($r->reviewState === 'pending' || RelevanceCuts::heldOverLimit($r)) { $out[] = (string) $r->fields['company']; }
        }
        return $out;
    }

    /** @return array<string, DatasetRow> */
    private function byName(): array
    {
        $out = [];
        foreach ($this->repo->forDataset($this->ds) as $r) { $out[(string) $r->fields['company']] = $r; }
        return $out;
    }

    public function test_rows_of_another_kind_are_cut_with_the_reason_the_user_sees_and_the_users_marks_win(): void
    {
        $this->rows();
        $this->answer([
            'Crawleo' => ['row_kind' => 'web crawling API', 'same_kind' => 'yes', 'quote' => 'Real-time web search and crawling API built for AI pipelines', 'confidence' => 0.95],
            'Peugeot' => ['row_kind' => 'automobile', 'same_kind' => 'no', 'quote' => 'Peugeot 3008 - SUV, RM 138,000 OTR Price', 'confidence' => 0.99],
            'MG' => ['row_kind' => 'automobile', 'same_kind' => 'no', 'quote' => 'MG ZS EV - Electric SUV', 'confidence' => 0.97],
            'Apify' => ['row_kind' => 'tools marketplace', 'same_kind' => 'unsure', 'quote' => 'Apify', 'confidence' => 0.6],
        ]);
        $out = $this->svc->applyRelevance($this->ds);

        $this->assertCount(1, $this->tape->calls, 'one call for the search\'s rows, all together');
        $call = $this->tape->calls[0];
        $this->assertSame(KindCheck::PURPOSE, $call->purpose, 'recorded under its own purpose');
        $prompt = $call->messages[1]['content'];
        $this->assertStringContainsString('ONE ROW IS: competitor', $prompt);
        foreach (['Crawleo', 'Peugeot', 'MG', 'Apify'] as $n) { $this->assertStringContainsString('"' . $n . '"', $prompt); }
        foreach (['Toyota', 'Mazda'] as $n) { $this->assertStringNotContainsString('"' . $n . '"', $prompt, 'a row the user marked is never asked about'); }

        $rows = $this->byName();
        $this->assertSame('cut', $rows['Peugeot']->reviewState);
        $this->assertSame('another kind of thing: automobile, not competitor', $rows['Peugeot']->reviewReason);
        $this->assertSame(['class' => 'out', 'cut' => true, 'code' => 'other_kind', 'reason' => 'another kind of thing: automobile, not competitor',
            'row_kind' => 'automobile', 'quote' => 'Peugeot 3008 - SUV, RM 138,000 OTR Price'], $rows['Peugeot']->notes['relevance']);
        $this->assertSame('cut', $rows['MG']->reviewState, 'a row held over the row limit is cut so: it never comes back as a result');
        $this->assertSame('another kind of thing: automobile, not competitor', $rows['MG']->reviewReason);
        $this->assertArrayNotHasKey(RelevanceCuts::HELD_NOTE, $rows['MG']->notes);
        $this->assertSame('pending', $rows['Crawleo']->reviewState);
        $this->assertSame('same', $rows['Crawleo']->notes['kind']['class']);
        $this->assertSame('pending', $rows['Apify']->reviewState, 'unsure: kept, noted');
        $this->assertSame('unsure', $rows['Apify']->notes['kind']['class']);
        $this->assertSame('kept', $rows['Toyota']->reviewState);
        $this->assertSame(['cut', 'not a competitor'], [$rows['Mazda']->reviewState, $rows['Mazda']->reviewReason]);
        $this->assertSame(['kind' => 'competitor', 'checked' => 4, 'cut' => [$rows['MG']->id, $rows['Peugeot']->id], 'unsure' => 1],
            ['kind' => $out['kind']['kind'], 'checked' => $out['kind']['checked'], 'cut' => (static function (array $c): array { sort($c); return $c; })($out['kind']['cut']), 'unsure' => $out['kind']['unsure']]);

        // A row is checked once per kind: the next pass end asks nothing of them.
        $this->svc->applyRelevance($this->ds);
        $this->assertCount(1, $this->tape->calls);

        // The user restores a row it cut: it is never cut again.
        $this->svc->markRows($this->ds, [$rows['Peugeot']->id], 'clear');
        $this->svc->applyRelevance($this->ds);
        $this->assertSame('pending', $this->byName()['Peugeot']->reviewState);
        $this->assertCount(1, $this->tape->calls, 'a restored row is the user\'s: not asked about again');
    }

    /**
     * A kind of thing is checked by its category alone: understand_first's "web scraping API" is an API to the check. Its
     * scope, and the facts that say what the request's named things are, are not given: they tell the row's subject, which
     * the other cuts judge. Only a relation (a competitor of something named) is given the request and the facts.
     */
    public function test_a_kind_of_thing_is_checked_by_its_category_alone(): void
    {
        $this->row('peugeot', ['company' => 'Peugeot', 'what_they_offer' => 'Peugeot 3008 - SUV, RM 138,000 OTR Price']);
        (new \ReflectionProperty($this->svc, 'records'))->getValue($this->svc)->patch($this->ds, static fn(Dataset $d): array => ['sources' => $d->sources + [
            'understanding' => ['kind' => 'web scraping API', 'kind_plural' => 'web scraping APIs', 'kind_synonyms' => ['scraping service'], 'criteria' => 'offers web scraping APIs',
                'relation' => 'competitors', 'subject' => 'Ujeebu', 'confidence' => 'high',
                'facts' => [['name' => 'Ujeebu', 'fact' => 'a web scraper API', 'url' => 'https://ujeebu.com/', 'own_site' => true]]]]]);
        $this->answer(['Peugeot' => ['row_kind' => 'car model', 'same_kind' => 'no', 'quote' => 'Peugeot 3008 - SUV', 'confidence' => 0.99]]);
        $this->svc->applyRelevance($this->ds);
        $prompt = $this->tape->calls[0]->messages[1]['content'];
        $this->assertSame('ONE ROW IS: API (also written: service)', strtok($prompt, "\n"), 'the category, and its other words\' categories');
        $this->assertStringNotContainsString('web scraping', strtok($prompt, "\n"));
        $this->assertStringNotContainsString('offers web scraping APIs', $prompt, 'its scope is the other cuts\' to judge, never the kind check\'s');
        $this->assertStringNotContainsString('REQUEST:', $prompt, 'a kind of thing needs no request; only a relation does');
        $this->assertStringNotContainsString('FACTS', $prompt, 'nor the facts: they tell its subject');
        $this->assertSame('another kind of thing: car model, not web scraping API', $this->byName()['Peugeot']->reviewReason, 'the reason names the kind as the user asked it');
    }

    /**
     * Phase 5's canary of "Find remote PHP jobs that require or prefer a master's degree" (understand_first and kind_net on,
     * run 3): the reading's kind was "remote PHP job", and the net, told one row is a "remote PHP job", judged the subject:
     * it cut "FRONTEND ANGULAR SYMFONY" (a Symfony job is a PHP job: a right row), "Staff Software Engineer" (a posting whose
     * own values do not say whether it is PHP) and "Technical Support Engineer 2" (no PHP job, but a job posting: the subject
     * check's to cut, not the kind net's), each named by its role ("frontend angular symfony developer": not a "job"). The
     * check is now told one row is a job: each of these postings is one, and none is cut.
     */
    public function test_phase_5s_remote_php_jobs_are_checked_as_jobs_and_none_is_cut(): void
    {
        $repo = $this->repo;
        $ds = $this->svc->createCustomDataset(WorkspaceContext::default(), "Find remote PHP jobs that require or prefer a master's degree", [
            ['name' => 'job_title', 'type' => 'string', 'required' => true, 'role' => 'identity'],
            ['name' => 'company', 'type' => 'string'], ['name' => 'job_url', 'type' => 'url'], ['name' => 'location', 'type' => 'string'],
        ], ['mode' => 'search', 'entity_type' => 'remote PHP job', 'entity_terms' => ['remote PHP jobs', 'remote PHP position', 'remote PHP role'],
            'understanding' => ['kind' => 'remote PHP job', 'kind_plural' => 'remote PHP jobs', 'kind_synonyms' => ['remote PHP position', 'remote PHP role'],
                'criteria' => "requires or prefers a master's degree", 'relation' => 'requires or prefers', 'subject' => "master's degree", 'confidence' => 'high']])->id;
        $postings = [
            'symfony' => ['job_title' => 'FRONTEND ANGULAR SYMFONY', 'company' => 'XKTalent Inc. - Rimutee', 'job_url' => 'https://remoteok.com/remote-jobs/remote-frontend-angular-symfony-xktalent-inc-rimutee-1128971', 'location' => 'Probably worldwide'],
            'staff' => ['job_title' => 'Staff Software Engineer', 'company' => 'Vast', 'job_url' => 'https://remoteok.com/remote-jobs/remote-staff-software-engineer-vast-1133761', 'location' => 'Puerto Rico'],
            'support' => ['job_title' => 'Technical Support Engineer 2', 'company' => 'DataBank', 'job_url' => 'https://remoteok.com/remote-jobs/remote-technical-support-engineer-2-databank-1134066', 'location' => 'United States'],
        ];
        $seen = ['host' => 'remoteok.com', 'url' => 'https://remoteok.com/remote-php-jobs', 'at' => '2026-11-17T02:30:00Z'];
        foreach ($postings as $id => $f) { $repo->saveWithNextRev(new DatasetRow($id, $ds, 1, $f, $seen, [], 50, 'pending', null, 'job_title:' . $id, [], [$seen])); }
        // A check of the category names each posting a job posting; in phase 5 it named them by their roles and answered no.
        $this->tape->answers[] = ['verdicts' => array_map(static fn(int $i): array => ['index' => $i, 'row_kind' => 'job posting', 'same_kind' => 'yes', 'quote' => '', 'confidence' => 0.95], [0, 1, 2])];
        $this->svc->applyRelevance($ds);

        $this->assertCount(1, $this->tape->calls);
        $prompt = $this->tape->calls[0]->messages[1]['content'];
        $this->assertSame('ONE ROW IS: job (also written: position, role)', strtok($prompt, "\n"), 'the category alone: never "remote", "PHP" or the degree');
        $this->assertStringNotContainsString('REQUEST:', $prompt);
        $this->assertStringNotContainsString("master", $prompt);
        foreach ($repo->forDataset($ds) as $r) { $this->assertSame('pending', $r->reviewState, (string) $r->fields['job_title'] . ' is a job: never cut as another kind'); }
        // And a role named as the row's kind is no cut once it carries the category's head (a "PHP job"), as before.
        $this->assertSame('same', KindCheck::verdict(['same_kind' => 'no', 'confidence' => 0.95, 'quote' => 'x', 'row_kind' => 'remote Symfony job'], ['n' => 'x'], 'job', ['position', 'role'])['class']);
    }

    public function test_a_kinds_category_is_its_head_noun_as_written(): void
    {
        $this->assertSame('job', KindCheck::category('remote PHP job'));
        $this->assertSame('job', KindCheck::category('remote PHP jobs'));
        $this->assertSame('API', KindCheck::category('web scraping APIs'));
        $this->assertSame('conference', KindCheck::category('tech conferences in Europe'));
        $this->assertSame('channel', KindCheck::category('personal finance YouTube channel'));
        $this->assertSame('apartment', KindCheck::category('apartment for rent'));
        $this->assertSame('offre', KindCheck::category("offre d'emploi PHP"), 'its linking words in the request languages');
        $this->assertSame('', KindCheck::category(''));
        // A drafter's entity type in another language: the category from the English entity term it states.
        $this->assertSame('job', KindCheck::resolved(['entity_type' => "offre d'emploi PHP", 'request_language' => 'fr',
            'terms' => [['language' => 'fr', 'entity' => ["offres d'emploi PHP"]], ['language' => 'en', 'entity' => ['PHP job', 'PHP jobs']]]])['category']);
        $this->assertSame("offre d'emploi PHP", KindCheck::resolved(['entity_type' => "offre d'emploi PHP", 'request_language' => 'fr',
            'terms' => [['language' => 'en', 'entity' => ['PHP job']]]])['kind'], 'the kind as the user\'s request names it, for the reason');
    }

    public function test_another_kind_cuts_only_on_the_rows_own_evidence_and_a_confident_check(): void
    {
        $values = ['company' => 'Apify', 'what_they_offer' => 'A marketplace of tools that get web data'];
        $this->assertSame('other', KindCheck::verdict(['same_kind' => 'no', 'confidence' => 0.9, 'quote' => 'A marketplace of tools', 'row_kind' => 'marketplace'], $values)['class']);
        $this->assertSame('unsure', KindCheck::verdict(['same_kind' => 'no', 'confidence' => 0.7, 'quote' => 'A marketplace of tools'], $values)['class'], 'not confident enough');
        $this->assertSame('unsure', KindCheck::verdict(['same_kind' => 'no', 'confidence' => 0.95, 'quote' => 'a software library'], $values)['class'], 'a quote that is none of its values');
        $this->assertSame('same', KindCheck::verdict(['same_kind' => 'yes', 'confidence' => 0.4], $values)['class']);
        $this->assertSame('unsure', KindCheck::verdict(['same_kind' => 'maybe'], $values)['class']);
    }

    /**
     * The net's first prompt, measured on the frozen searches' rows (2026-11-16), cut rows of the right kind for another of the
     * request's conditions: seven space technology conferences of a "tech conference" search, eleven conferences of 2026 (row
     * kind "tech conference", answered no), three dentists for their foreign phone numbers, a scraping service of a "web scraping
     * API" search. The check now judges the category only, and a row whose own kind has the search kind's head noun, or one of
     * its other words', is never another kind.
     */
    public function test_a_row_of_the_kinds_category_is_never_another_kind_whatever_else_the_check_answered(): void
    {
        $v = static fn(string $rowKind, string $kind, array $also = []): string => KindCheck::verdict(['same_kind' => 'no', 'confidence' => 0.95, 'quote' => 'x', 'row_kind' => $rowKind], ['n' => 'x'], $kind, $also)['class'];
        $this->assertSame('same', $v('tech conference', 'tech conference'));
        $this->assertSame('same', $v('space technology conference', 'tech conference'));
        $this->assertSame('same', $v('web scraping service', 'web scraping API', ['web scraping service', 'scraping API provider']));
        $this->assertSame('same', $v('dentist with international phone', 'dentist'), 'its head is the kind\'s (a word after "with" is a condition)');
        $this->assertSame('unsure', $v('', 'dentist'), 'no kind said for the row: nothing shows another');
        $this->assertSame('other', $v('automotive SUV', 'competitor', ['rival']));
        $this->assertSame('other', $v('browser automation library', 'web scraping API', ['web scraping service']));
        $this->assertSame('conference', KindCheck::head('tech conferences in Europe'));
        $this->assertSame(['web scraping APIs', 'web scraping service'], KindCheck::resolved(['understanding' => ['kind' => 'web scraping API', 'kind_plural' => 'web scraping APIs',
            'kind_synonyms' => ['web scraping service'], 'confidence' => 'high']])['also']);
        $this->assertSame(['software company'], KindCheck::resolved(['entity_type' => 'competitor', 'entity_terms' => ['competitors', 'rivals', 'software company']])['also'], 'never a relation word as another word for the kind');
    }

    public function test_what_one_row_is_is_understand_firsts_kind_else_the_drafters_entity_type(): void
    {
        $this->assertSame('web scraping API', KindCheck::resolved(['entity_type' => 'web scraping API', 'understanding' => ['kind' => 'web scraping API', 'confidence' => 'high']])['kind']);
        $this->assertSame('competitor', KindCheck::resolved(['entity_type' => 'competitor', 'understanding' => ['kind' => 'competitor', 'confidence' => 'low']])['kind'],
            'a reading that states only a relation leaves the drafter\'s');
        $this->assertSame('dentist', KindCheck::resolved(['entity_type' => 'dentist'])['kind']);
        $this->assertSame('', KindCheck::resolved([])['kind']);
    }

    /**
     * On since 2026-11-17 (its live check on recorded passes cut no right row of the gated canaries; competitors-feedback's
     * floor lowered from 79 to 64 for the 14 rows it cuts there, with the operator's approval: docs/regression.md). Turned
     * off for a process (SJ_PARKED_OFF), it asks nothing and cuts nothing; with the switches as committed, it asks.
     */
    /**
     * Under a relation of another kind (relation_direction: the users of web data APIs), a row that is itself the subject's
     * kind is cut apart from the other kinds, on its own subject confidence; when the person answers the side question the
     * other way (the relation is gone), it comes back and is checked again under what is asked now.
     */
    public function test_the_subjects_own_kind_is_cut_apart_and_comes_back_when_the_side_changes(): void
    {
        putenv(Parked::ENV . '=kind_net,relation_direction');
        $relation = ['word' => 'users', 'direction' => 'other_kind', 'subject' => 'web data APIs'];
        $this->svc->patchDataset($this->ds, static fn(Dataset $d): array => ['sources' => ['entity_type' => 'company', 'relation' => $relation] + $d->sources]);
        $this->row('gridscrape', ['company' => 'Gridscrape', 'what_they_offer' => 'Web scraping API for developers']);
        $this->row('pipelead', ['company' => 'Pipelead', 'what_they_offer' => 'Sales automation built on web data']);
        $this->answer([
            // The category "unsure" at 0.7 (as the live check answered sellers), the subject verdict sure on its own.
            'Gridscrape' => ['row_kind' => 'web scraping software', 'same_kind' => 'unsure', 'quote' => 'Gridscrape', 'confidence' => 0.7,
                'subject_kind' => 'yes', 'subject_quote' => 'Web scraping API for developers', 'subject_confidence' => 0.9],
            'Pipelead' => ['row_kind' => 'sales software', 'same_kind' => 'yes', 'quote' => 'Pipelead', 'confidence' => 0.9, 'subject_kind' => 'no', 'subject_quote' => 'Sales automation'],
        ]);
        $out = $this->svc->applyRelevance($this->ds);
        $rows = $this->byName();
        $this->assertSame('cut', $rows['Gridscrape']->reviewState);
        $this->assertSame(KindCheck::SUBJECT_CODE, $rows['Gridscrape']->notes['relevance']['code']);
        $this->assertSame([], $out['kind']['cut'], 'another kind: none');
        $this->assertSame([$rows['Gridscrape']->id], $out['kind']['subject_cut'], 'the subject\'s own kind, said apart');
        $this->assertStringContainsString("1 row was cut as the request's subject itself", RelevanceCuts::subjectNotice($out['kind']));
        $this->assertStringContainsString('subject_confidence', $this->tape->calls[0]->messages[0]['content']);
        // The next pass end, same relation: nothing asked again.
        $this->svc->applyRelevance($this->ds);
        $this->assertCount(1, $this->tape->calls);

        // The person answers "Sellers": no relation of another kind any more. The seller comes back and both are checked again.
        $this->svc->patchDataset($this->ds, static fn(Dataset $d): array => ['sources' => array_diff_key($d->sources, ['relation' => 1])]);
        $this->tape->answers[] = ['verdicts' => [['index' => 0, 'row_kind' => 'web scraping software', 'same_kind' => 'yes', 'quote' => 'Gridscrape', 'confidence' => 0.9],
            ['index' => 1, 'row_kind' => 'sales software', 'same_kind' => 'yes', 'quote' => 'Pipelead', 'confidence' => 0.9]]];
        $out = $this->svc->applyRelevance($this->ds);
        $this->assertCount(2, $this->tape->calls);
        $this->assertSame('pending', $this->byName()['Gridscrape']->reviewState);
        $this->assertSame([$rows['Gridscrape']->id], $out['kind']['restored']);
        $this->assertStringContainsString("came back: the side asked for changed", RelevanceCuts::subjectNotice($out['kind']));
        // Without a relation of another kind nothing is said apart.
        putenv(Parked::ENV . '=kind_net');
        $this->assertSame('', RelevanceCuts::subjectNotice(['kind' => 'company', 'checked' => 1, 'cut' => ['x'], 'unsure' => 0, 'failed' => 0]));
    }

    /**
     * With kind_qualifier on, each row is also asked whether it is the kind as the request qualifies it (the comparison
     * study's "artificial intelligence conferences", drafted as "conference"): one whose own values clearly show another main
     * topic is cut, one they do not show is kept unconfirmed, one that is it stays; nothing about dates or places is asked.
     */
    public function test_the_requests_own_qualifiers_cut_what_clearly_fails_and_mark_what_is_unclear(): void
    {
        putenv(Parked::ENV . '=kind_net,kind_qualifier');
        $this->svc->patchDataset($this->ds, static fn(Dataset $d): array => ['objective' => 'Artificial intelligence and machine learning conferences in Europe in 2027',
            'sources' => ['entity_type' => 'conference'] + $d->sources]);
        $this->row('neurips', ['company' => 'NeurIPS Europe Workshop', 'what_they_offer' => 'Machine learning research conference'], sourced: true);
        $this->row('fair', ['company' => 'Smart Manufacturing World Summit', 'what_they_offer' => 'Industry 4.0 summit; AI is one of twelve themes'], sourced: true);
        $this->row('bare', ['company' => 'Summit 2027'], sourced: true);
        $this->answer([
            'NeurIPS Europe Workshop' => ['row_kind' => 'conference', 'same_kind' => 'yes', 'quote' => 'Machine learning research conference', 'confidence' => 0.95,
                'meets' => 'yes', 'meets_quote' => 'Machine learning research conference', 'meets_confidence' => 0.95],
            'Smart Manufacturing World Summit' => ['row_kind' => 'manufacturing summit', 'same_kind' => 'yes', 'quote' => 'Industry 4.0 summit', 'confidence' => 0.9,
                'meets' => 'no', 'meets_quote' => 'Industry 4.0 summit; AI is one of twelve themes', 'meets_confidence' => 0.9],
            'Summit 2027' => ['row_kind' => 'event', 'same_kind' => 'unsure', 'quote' => 'Summit 2027', 'confidence' => 0.5, 'meets' => 'unsure', 'meets_quote' => '', 'meets_confidence' => 0.3],
        ]);
        $out = $this->svc->applyRelevance($this->ds);
        $call = $this->tape->calls[0];
        $this->assertStringContainsString('meets, for each row', $call->messages[0]['content']);
        $this->assertStringContainsString('REQUEST: Artificial intelligence and machine learning conferences in Europe in 2027', $call->messages[1]['content']);
        $rows = $this->byName();
        $this->assertSame('cut', $rows['Smart Manufacturing World Summit']->reviewState);
        $this->assertSame(KindCheck::UNMET_CODE, $rows['Smart Manufacturing World Summit']->notes['relevance']['code']);
        $this->assertStringStartsWith('not what the request asks for: manufacturing summit', (string) $rows['Smart Manufacturing World Summit']->reviewReason);
        $this->assertSame('pending', $rows['NeurIPS Europe Workshop']->reviewState);
        $this->assertSame('pending', $rows['Summit 2027']->reviewState, 'unclear: kept');
        $this->assertContains(KindCheck::UNCONFIRMED, $rows['Summit 2027']->fieldSources['company'][0]['flags'] ?? []);
        $this->assertNotContains(KindCheck::UNCONFIRMED, $rows['NeurIPS Europe Workshop']->fieldSources['company'][0]['flags'] ?? []);
        $this->assertSame([$rows['Smart Manufacturing World Summit']->id], $out['kind']['unmet']);
        $this->assertSame(1, $out['kind']['unconfirmed']);
        $this->assertSame("1 row was cut: their own values show they are not what the request asks for (another topic, specialty or role). 1 row needs a check: their own values do not show they are what the request asks for; not in the results until you restore it.",
            RelevanceCuts::qualifierNotice($out['kind']));
        // Checked once with the qualifiers: nothing is asked again.
        $this->svc->applyRelevance($this->ds);
        $this->assertCount(1, $this->tape->calls);
    }

    public function test_switched_off_the_qualifiers_are_never_asked(): void
    {
        putenv(Parked::ENV . '=kind_net');
        $this->svc->patchDataset($this->ds, static fn(Dataset $d): array => ['objective' => 'Artificial intelligence conferences in Europe in 2027',
            'sources' => ['entity_type' => 'conference'] + $d->sources]);
        $this->row('fair', ['company' => 'Smart Manufacturing World Summit', 'what_they_offer' => 'Industry 4.0 summit']);
        $this->answer(['Smart Manufacturing World Summit' => ['row_kind' => 'summit', 'same_kind' => 'yes', 'quote' => 'Industry 4.0 summit', 'confidence' => 0.9]]);
        $out = $this->svc->applyRelevance($this->ds);
        $call = $this->tape->calls[0];
        $this->assertStringNotContainsString('meets', $call->messages[0]['content']);
        $this->assertStringNotContainsString('REQUEST:', $call->messages[1]['content']);
        $this->assertArrayNotHasKey('meets', $call->schema['properties']['verdicts']['items']['properties']);
        $this->assertArrayNotHasKey('unmet', $out['kind']);
        $this->assertSame('pending', $this->byName()['Smart Manufacturing World Summit']->reviewState);
    }

    public function test_a_rows_evidence_of_being_a_user_is_judged_with_its_values(): void
    {
        // buyer_sources (parked): the page's words naming the row a user of the request's subject go to the net with its values.
        putenv(Parked::ENV . '=kind_net,relation_direction,buyer_sources,kind_qualifier');
        $this->svc->patchDataset($this->ds, static fn(Dataset $d): array => ['objective' => 'Companies that use web data APIs',
            'sources' => ['entity_type' => 'company', 'relation' => ['word' => 'users', 'direction' => 'other_kind', 'subject' => 'web data APIs']] + $d->sources]);
        $this->row('acme', ['company' => 'Acme Retail', 'what_they_offer' => 'Retail chain'], notes: ['evidence' => ['quote' => 'Acme Retail uses Vendor A to track prices.', 'url' => 'https://vendor-a.test/customers']]);
        $this->row('bore', ['company' => 'Borealis Foods', 'what_they_offer' => 'Frozen foods']);
        $this->answer([]);
        $this->svc->applyRelevance($this->ds);
        $rows = (string) $this->tape->calls[0]->messages[1]['content'];
        $this->assertStringContainsString('"relation_evidence":"Acme Retail uses Vendor A to track prices."', $rows);
        $this->assertSame(1, substr_count($rows, 'relation_evidence'), 'only the row that has it');
    }

    public function test_a_row_that_shows_only_an_acronym_is_judged_with_what_its_page_says_of_it(): void
    {
        // kind_qualifier (parked): the snippet of its page where it is named (notes.entry_text, EntryText) goes with its values.
        putenv(Parked::ENV . '=kind_net,kind_qualifier');
        $this->svc->patchDataset($this->ds, static fn(Dataset $d): array => ['objective' => 'Artificial intelligence conferences in Europe in 2027',
            'sources' => ['entity_type' => 'conference'] + $d->sources]);
        $this->row('nips', ['company' => 'NeurIPS 2027'], notes: ['entry_text' => 'NeurIPS 2027 - the annual conference on neural information processing systems']);
        $this->row('fair', ['company' => 'Hannover Fair']);
        $this->answer([]);
        $this->svc->applyRelevance($this->ds);
        $rows = (string) $this->tape->calls[0]->messages[1]['content'];
        $this->assertStringContainsString('"listing_text":"NeurIPS 2027 - the annual conference on neural information processing systems"', $rows);
        $this->assertSame(1, substr_count($rows, 'listing_text'), 'only the row that has it');
        $this->assertStringContainsString("listing_text is what the page it was read from says of it", $this->tape->calls[0]->messages[0]['content']);
    }

    public function test_switched_off_nothing_is_asked_and_nothing_cut(): void
    {
        $this->assertTrue(Parked::switches()['kind_net']['on'], 'on as committed since 2026-11-17');
        putenv(Parked::ENV);
        putenv(Parked::OFF_ENV . '=kind_net');
        try {
            $this->rows();
            $this->svc->applyRelevance($this->ds);
            $this->assertSame([], $this->tape->calls);
            $this->assertSame('pending', $this->byName()['Peugeot']->reviewState);
        } finally {
            putenv(Parked::OFF_ENV);
        }
        // The switches as committed, no environment: the net is on and checks the rows.
        $this->answer(['Peugeot' => ['row_kind' => 'automobile', 'same_kind' => 'no', 'quote' => 'Peugeot 3008 - SUV, RM 138,000 OTR Price', 'confidence' => 0.99]]);
        $this->svc->applyRelevance($this->ds);
        $this->assertCount(1, $this->tape->calls);
        $this->assertSame('another kind of thing: automobile, not competitor', $this->byName()['Peugeot']->reviewReason);
    }
}

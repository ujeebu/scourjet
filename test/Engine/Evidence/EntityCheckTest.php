<?php

declare(strict_types=1);

namespace App\Test\Engine\Evidence;

use App\Lib\Engine\Evidence\{EntityCheck, EvidenceGate, EvidencePages, EvidenceTally, ValueSpans};
use App\Lib\LocalModels\LocalModels;
use App\Test\Support\FakeModels;
use PHPUnit\Framework\TestCase;

/** Whose a value is on its page (the parked model_entity_check): the row's name on its line, else the nearest name GLiNER finds. */
final class EntityCheckTest extends TestCase
{
    private const TIMEOUT_NY = "Hawksmoor\n\n**Why we love it?** An ode to dry-aged steaks. The only U.S. steakhouse to be B Corp certified, Hawksmoor sources its beef locally.\n\n"
        . "Stretch Pizza\n\n**Why we love it?** Long-fermented dough in the West Village.\n\n**Address:** 35 Grove St, New York";
    private const AIRMEET = "Airmeet is the event platform. Victoria Younes Executive Events Manager United States “Airmeet enables seamless remote work.” "
        . "Shivam A. Executive Assistant India “Airmeet enhances virtual conferences.” Offices in Bengaluru, India and San Francisco.";

    protected function tearDown(): void
    {
        LocalModels::use(null);
    }

    /** A fake GLiNER: the names it is given, found wherever the text writes them. */
    private static function models(array $names): FakeModels
    {
        return (new FakeModels())->glinerWith(static function (string $text) use ($names): array {
            $out = [];
            foreach ($names as $label => $list) {
                foreach ($list as $n) {
                    $off = 0;
                    while (($at = mb_strpos($text, $n, $off)) !== false) {
                        $out[$label][] = ['text' => $n, 'start' => $at, 'end' => $at + mb_strlen($n), 'confidence' => 0.9];
                        $off = $at + 1;
                    }
                }
            }
            return ['entities' => $out];
        });
    }

    public function test_a_country_is_found_by_any_of_its_names_and_its_abbreviation(): void
    {
        $spans = ValueSpans::find(self::TIMEOUT_NY, 'USA');
        $this->assertCount(1, $spans);
        $this->assertSame('U.S.', mb_substr(self::TIMEOUT_NY, $spans[0]['start'], $spans[0]['end'] - $spans[0]['start']));
        $this->assertSame([], ValueSpans::find('sausages and Thai Disco Fries', 'USA'), 'never inside a word');
        $this->assertCount(1, ValueSpans::find('Restaurant in København, Denmark', 'Copenhagen'));
        $this->assertCount(1, ValueSpans::find('Hecho en España', 'Espana'));
    }

    public function test_the_value_on_its_entrys_own_line_is_its_own_and_said_of_another_is_flagged(): void
    {
        $check = new EntityCheck(self::models(['restaurant' => ['Hawksmoor', 'Stretch Pizza']]), 'restaurant');
        $this->assertSame('own', $check->check('Hawksmoor', [['key' => 'Country', 'value' => 'USA', 'text' => self::TIMEOUT_NY]])['Country']['verdict']);
        $v = $check->check('Stretch Pizza', [['key' => 'Country', 'value' => 'USA', 'text' => self::TIMEOUT_NY]])['Country'];
        $this->assertSame(['verdict' => 'other', 'why' => 'the nearest name is another restaurant', 'said_of' => 'Hawksmoor'], $v);
    }

    public function test_another_company_before_a_value_owns_it_and_a_person_never_does(): void
    {
        $models = self::models(['person' => ['Shivam A.', 'Victoria Younes'], 'company' => ['Airmeet', 'Hopin']]);
        $check = new EntityCheck($models, 'SaaS company');
        $text = self::AIRMEET;
        $quoteOnly = mb_substr($text, 0, mb_strpos($text, 'Offices'));
        $this->assertSame('unknown', $check->check('Airmeet', [['key' => 'Country', 'value' => 'India', 'text' => $quoteOnly]])['Country']['verdict'],
            'a testimonial\'s speaker is a person: people are not read as owners (an entry\'s chef or author stands beside its values as often)');
        $this->assertSame('other', $check->check('Airmeet', [['key' => 'Country', 'value' => 'Germany', 'text' => 'Compare it with Hopin, Berlin, Germany.']])['Country']['verdict']);
        $this->assertSame([['Compare it with Hopin, Berlin, Germany.'], ['saas company', 'company', 'organization'], []], $models->callsOf('gliner')[1], 'the kind and companies are asked');
    }

    public function test_the_entrys_own_name_nearer_than_anothers_keeps_it_and_a_name_in_a_link_is_none(): void
    {
        $table = "| 1Roborock S7 Pro Ultra | 1,7 | ab564,00 € |\n| 2Dreame L20 Ultra | 1,8 | ab599,00 € |";
        $check = new EntityCheck(self::models(['robot vacuum cleaner model' => ['S7 Pro Ultra']]), 'robot vacuum cleaner model');
        $v = $check->check('Dreame', [['key' => 'Model', 'value' => 'L20 Ultra', 'text' => $table]])['Model'];
        $this->assertSame(['verdict' => 'own', 'why' => "the entry's name stands nearer"], $v, 'the glued cell "2Dreame" names Dreame');
        $jobs = "https://www.linkedin.com/jobs/view/senior-engineer-atlas-agent-engine-at-mongodb-44\nReddit, Inc.\nSenior Software Engineer - DevX";
        $check = new EntityCheck(self::models(['job posting' => ['Atlas Agent Engine']]), 'job posting');
        $this->assertSame('unknown', $check->check('Reddit, Inc.', [['key' => 'Title', 'value' => 'Senior Software Engineer - DevX', 'text' => $jobs]])['Title']['verdict']);
    }

    public function test_a_value_not_found_as_written_is_not_read(): void
    {
        $models = self::models([]);
        $check = new EntityCheck($models, '');
        $this->assertSame('unknown', $check->check('Atomix', [['key' => 'Rating', 'value' => '4.5', 'text' => 'Rated four and a half']])['Rating']['verdict']);
        $this->assertSame([], $models->callsOf('gliner'), 'nothing asked');
    }

    public function test_the_sidecar_down_reads_nothing_and_says_so_once(): void
    {
        $models = (new FakeModels())->down('connection refused');
        LocalModels::use($models);
        $check = new EntityCheck($models, 'restaurant');
        $this->assertSame('unknown', $check->check('Stretch Pizza', [['key' => 'Country', 'value' => 'USA', 'text' => self::TIMEOUT_NY]])['Country']['verdict']);
        $this->assertSame(["The local models did not answer (connection refused): Whose values were left to the rules, as without them"], $check->drainNotices());
    }

    public function test_the_gate_drops_a_value_said_of_another_entry_and_recites_one_another_page_shows_for_it(): void
    {
        $saved = ['https://www.timeout.com/newyork/best' => [self::TIMEOUT_NY], 'https://stretch.test/' => ["Stretch Pizza, 35 Grove St, New York, USA"]];
        $schema = [['name' => 'Restaurant', 'type' => 'string', 'role' => 'identity'], ['name' => 'Country', 'type' => 'string', 'role' => 'value']];
        $gate = new EvidenceGate(new EvidencePages(static fn(string $url): array => $saved[$url] ?? []), $schema);
        $gate->useEntityCheck(new EntityCheck(self::models(['restaurant' => ['Hawksmoor', 'Stretch Pizza']]), 'restaurant'));
        $values = ['Restaurant' => 'Stretch Pizza', 'Country' => 'USA'];
        $own = ['Restaurant' => 'https://www.timeout.com/newyork/best', 'Country' => 'https://www.timeout.com/newyork/best'];
        $v = $gate->check($values, $own, [], ['https://www.timeout.com/newyork/best']);
        $this->assertSame(['Country' => 'https://www.timeout.com/newyork/best'], $v['dropped']);
        $this->assertSame(['Country' => 'Hawksmoor'], $v['other']);
        $this->assertArrayHasKey('Restaurant', $v['kept']);
        $v = $gate->check($values, $own, [], ['https://www.timeout.com/newyork/best', 'https://stretch.test/']);
        $this->assertSame(['Country' => 'https://stretch.test/'], $v['recited'], 'its own page shows it for it');
        $this->assertSame([], $v['dropped']);

        $tally = new EvidenceTally();
        $said = $tally->note($gate->check($values, $own, [], []), $values, 'Restaurant');
        $this->assertSame(['Country: a value its page says of another entry is not kept for this one (said of another entry): e.g. "USA", said of "Hawksmoor"'], $said);
        $this->assertSame('Every value kept is on the page it cites: 1 said of another entry on their page, not kept for this one', $tally->line());
        $hawks = $gate->check(['Restaurant' => 'Hawksmoor', 'Country' => 'USA'], $own, [], []);
        $this->assertSame([], $hawks['dropped'], 'its own "U.S."');
    }

    public function test_off_the_gate_keeps_a_value_its_page_shows_whoever_it_is_said_of(): void
    {
        $saved = ['https://www.timeout.com/newyork/best' => [self::TIMEOUT_NY]];
        $schema = [['name' => 'Restaurant', 'type' => 'string', 'role' => 'identity'], ['name' => 'Country', 'type' => 'string', 'role' => 'value']];
        $gate = new EvidenceGate(new EvidencePages(static fn(string $url): array => $saved[$url] ?? []), $schema);
        $own = ['Restaurant' => 'https://www.timeout.com/newyork/best', 'Country' => 'https://www.timeout.com/newyork/best'];
        $v = $gate->check(['Restaurant' => 'Stretch Pizza', 'Country' => 'USA'], $own, [], []);
        $this->assertSame([], $v['dropped']);
        $this->assertArrayNotHasKey('other', $v);
    }

    public function test_the_name_beside_a_rank_is_the_rows_name(): void
    {
        $schema = [['name' => 'Rank', 'type' => 'string', 'role' => 'identity'], ['name' => 'Restaurant', 'type' => 'string', 'role' => 'value']];
        $this->assertSame('Maido', EntityCheck::nameOf(['Rank' => '1', 'Restaurant' => 'Maido'], $schema));
        $this->assertSame('Airmeet', EntityCheck::nameOf(['Company' => 'Airmeet'], [['name' => 'Company', 'type' => 'string', 'role' => 'identity']]));
    }
}

<?php
namespace App\Test\Feedback;

use App\Lib\Harvester\Feedback\{HostKnowledgeFacts, LabelStore, MarkFacts, SiteFactSink};
use App\Lib\Harvester\Knowledge\HostKnowledge;
use PHPUnit\Framework\TestCase;

class MarkFactsTest extends TestCase
{
    private static function cell(string $row, string $code, string $value, string $url, string $type = 'phone', string $dataset = 'd1'): array
    {
        return ['dataset' => $dataset, 'row' => $row, 'column' => 'phone', 'mark' => 'cell', 'code' => $code, 'value' => $value,
            'url' => $url, 'host' => 'dir.example', 'layout' => '/shops/*', 'field_type' => $type];
    }

    public function test_two_rows_marking_one_contact_as_another_entrys_make_it_the_sites_own(): void
    {
        $store = new LabelStore();
        $hk = new HostKnowledge(null);
        $facts = new MarkFacts($store, new HostKnowledgeFacts($hk));

        $a = $store->append('w', self::cell('r1', 'other_entity', '+212 522 11 22 33', 'https://dir.example/shops/a-1'));
        $this->assertSame([], $facts->derive('w', [$a]), 'one mark is no fact');
        $this->assertSame([], $hk->siteContacts('dir.example'));

        $b = $store->append('w', self::cell('r2', 'other_entity', '0522112233', 'https://dir.example/shops/b-2'));
        $noted = $facts->derive('w', [$b]);
        $this->assertCount(1, $noted);
        $this->assertSame(['site_contact', 'phone:22112233', 2, 'mark'], [$noted[0]['kind'], $noted[0]['key'], $noted[0]['marks'], $noted[0]['source']]);
        $this->assertSame(['phone:22112233'], $hk->siteContacts('dir.example'), 'written through HostKnowledge: two pages make it known');
    }

    public function test_marks_of_other_reasons_values_or_a_cleared_mark_make_no_contact_fact(): void
    {
        $store = new LabelStore();
        $hk = new HostKnowledge(null);
        $facts = new MarkFacts($store, new HostKnowledgeFacts($hk));
        $store->append('w', self::cell('r1', 'other_entity', '0522112233', 'https://dir.example/shops/a-1'));
        $store->append('w', self::cell('r2', 'wrong_value', '0522112233', 'https://dir.example/shops/b-2'));
        $store->append('w', self::cell('r3', 'other_entity', '0600000000', 'https://dir.example/shops/c-3'));
        // The same row marked twice is one mark.
        $store->append('w', self::cell('r1', 'other_entity', '0522112233', 'https://dir.example/shops/a-1'));
        $this->assertSame([], array_filter(MarkFacts::facts($store->current('w')), fn($f) => $f['kind'] === 'site_contact'));

        $last = $store->append('w', self::cell('r4', 'other_entity', '0522112233', 'https://dir.example/shops/d-4'));
        $store->append('w', ['mark' => 'clear', 'code' => null] + self::cell('r4', '', '', ''));
        $this->assertSame([], $facts->derive('w', [$last]));
        $this->assertSame([], $hk->siteContacts('dir.example'));
    }

    public function test_facts_hostknowledge_does_not_keep_are_declined_for_the_rules_store(): void
    {
        $store = new LabelStore();
        $seen = [];
        $sink = new class($seen) implements SiteFactSink {
            public function __construct(public array &$seen) {}
            public function note(array $fact): bool { $this->seen[] = $fact; return true; }
        };
        $facts = new MarkFacts($store, $sink);
        $cut = fn(string $row) => ['dataset' => 'd1', 'row' => $row, 'column' => null, 'mark' => 'cut', 'code' => 'not_entity',
            'value' => 'All shops', 'url' => "https://dir.example/shops/$row-list", 'host' => 'dir.example', 'layout' => '/shops/*', 'field_type' => null];
        $store->append('w', $cut('r1'));
        $noted = $facts->derive('w', [$store->append('w', $cut('r2'))]);
        $this->assertSame('not_entity', $noted[0]['kind']);
        $this->assertSame(['https://dir.example/shops/r1-list', 'https://dir.example/shops/r2-list'], $noted[0]['pages']);

        // HostKnowledge keeps no such fact: the adapter declines it.
        $this->assertFalse((new HostKnowledgeFacts(new HostKnowledge(null)))->note($noted[0]));
    }
}

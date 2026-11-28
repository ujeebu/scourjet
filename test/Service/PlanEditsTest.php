<?php
namespace App\Test\Service;

use App\Lib\Harvester\Service\{AiActionRefused, AssistReply, PlanEdits};
use App\Lib\Harvester\Policy\ContentRefused;
use PHPUnit\Framework\TestCase;

/**
 * PlanEdits (preflight C17): the plan's edits as pure functions, the same for the plan card and an applied change; and the
 * command center's replies to a refusal (AssistReply::policy, ::funds) and to a change read (AssistReply::proposal).
 */
final class PlanEditsTest extends TestCase
{
    private const SCHEMA = [['name' => 'company', 'type' => 'string', 'role' => 'identity'], ['name' => 'phone_number', 'type' => 'string'], ['name' => 'city', 'type' => 'string']];

    public function test_a_column_is_found_by_its_name_or_label_and_added_as_plain_text(): void
    {
        $this->assertSame(1, PlanEdits::columnAt(self::SCHEMA, 'Phone_Number'));
        $this->assertNull(PlanEdits::columnAt(self::SCHEMA, 'Phone number'), 'by name only, as the card posts it');
        $this->assertSame(1, PlanEdits::columnAt(self::SCHEMA, 'phone number', true), 'or by its label');
        $this->assertSame(['name' => 'Opening hours', 'type' => 'string', 'role' => 'value', 'required' => false], PlanEdits::withColumn(self::SCHEMA, 'Opening hours')[3]);
    }

    public function test_a_column_that_tells_rows_apart_or_is_the_last_is_never_removed(): void
    {
        $this->assertFalse(PlanEdits::removable(self::SCHEMA, [], 0), 'identity');
        $this->assertTrue(PlanEdits::removable(self::SCHEMA, [], 2));
        $this->assertFalse(PlanEdits::removable(self::SCHEMA, ['company+city'], 2), 'in the duplicate key');
        $this->assertFalse(PlanEdits::removable([['name' => 'city']], [], 0), 'the last');
        $this->assertFalse(PlanEdits::removable(self::SCHEMA, [], 7));
        $this->assertSame(['company', 'phone_number'], PlanEdits::dedupKeyFor(['company', 'company+city', 'phone_number'], [self::SCHEMA[0], self::SCHEMA[1]]),
            'kept to the columns left: an entry naming one removed goes');
    }

    public function test_the_place_is_the_persons_or_anywhere(): void
    {
        $src = ['search_terms' => ['x'], 'location' => 'Casablanca', 'serp_location' => 'Casablanca, Morocco'];
        $this->assertSame(['search_terms' => ['x'], 'location' => 'Maarif', 'serp_location' => 'Maarif', 'location_source' => 'caller'], PlanEdits::where($src, 'Maarif'));
        $this->assertSame(['search_terms' => ['x']], PlanEdits::where($src + ['location_source' => 'caller'], ' '));
    }

    public function test_searches_drop_and_add_and_never_leave_none_when_asked(): void
    {
        $this->assertSame(['a', 'c', 'd'], PlanEdits::searches(['a', 'b', 'c'], ['b'], ['d', 'a', '']));
        $this->assertSame([], PlanEdits::searches(['a', 'b'], ['a', 'b'], []), 'the card refuses this itself');
        $this->assertSame(['a'], PlanEdits::searches(['a', 'b'], ['a', 'b'], [], true));
        $this->assertSame(['n'], PlanEdits::searches(['a', 'b'], ['a', 'b'], ['n'], true), 'replaced, none kept');
        $this->assertSame([], PlanEdits::searches([], [], [], true));
    }

    public function test_the_reading_of_the_request_changes_as_the_cards_edit_makes_it(): void
    {
        $body = ['queries' => ['q'], 'understanding' => ['kind' => 'dentist', 'kind_plural' => 'dentists', 'kind_synonyms' => ['dental surgeon'], 'criteria' => 'open late'],
            'entity_type' => 'dentist', 'entity_terms' => ['dentist', 'dental surgeon']];
        [$b, $src] = PlanEdits::understanding($body, ['location' => 'Rabat'], null, 'open on Sundays');
        $this->assertSame(['dentist', 'dentists', 'open on Sundays', true], [$b['understanding']['kind'], $b['understanding']['kind_plural'], $b['understanding']['criteria'], $b['understanding']['edited']]);
        $this->assertSame([['dentist', 'dental surgeon'], 'Rabat', ['dentist', 'dental surgeon'], 'dentist'], [$b['entity_terms'], $src['location'], $src['entity_terms'], $src['entity_type']]);

        [$b, $src] = PlanEdits::understanding($body, ['entity_terms' => ['dentist']], 'dental laboratory', null);
        $this->assertSame(['dental laboratory', '', [], 'open late'], [$b['understanding']['kind'], $b['understanding']['kind_plural'] ?? '', $b['understanding']['kind_synonyms'] ?? [], $b['understanding']['criteria']]);
        $this->assertSame([[], 'dental laboratory'], [$b['entity_terms'], $b['entity_type']]);
        $this->assertArrayNotHasKey('entity_terms', $src, 'the old kind\'s words go');

        // The search's own reading when the plan has none, as the card reads it; the plan is given none.
        [$b, $src] = PlanEdits::understanding(['queries' => ['q']], ['understanding' => ['kind' => 'dentist']], null, 'open late');
        $this->assertArrayNotHasKey('understanding', $b);
        $this->assertSame('open late', $src['understanding']['criteria']);
        $this->assertNull(PlanEdits::understanding(['queries' => ['q']], [], 'dentist', 'open late'), 'no reading to change');
    }

    public function test_the_replies_to_a_refusal_and_a_proposal(): void
    {
        $this->assertSame(['refused', 'limit'], array_slice(array_values(AssistReply::policy(new ContentRefused('edit', ContentRefused::TOO_LONG, null, 300))), 0, 2));
        $this->assertStringContainsString('Keep it under 300 characters', AssistReply::policy(new ContentRefused('edit', ContentRefused::TOO_LONG, null, 300))['message']);
        $this->assertSame(['refused', 'funds'], array_slice(array_values(AssistReply::funds(new AiActionRefused('out_of_credits'))), 0, 2));
        $this->assertStringNotContainsString('<', AssistReply::funds(new AiActionRefused('out_of_credits'))['message'], 'plain text');

        $p = AssistReply::proposal('chg_0123456789ab', 'How I read your change', [['what' => 'Where', 'from' => 'A', 'to' => 'B', 'detail' => []]], ['apply', 'edit', 'skip'], '', 'Apply', 'only B');
        $this->assertSame($p, AssistReply::clean($p), 'a proposal is the contract as it is made');
        $long = AssistReply::clean(['kind' => 'proposal', 'id' => 'x', 'changes' => [['what' => 'Searches', 'to' => '70 removed', 'detail' => array_map(static fn(int $i): string => str_repeat('q', 250) . $i, range(1, 70))]]]);
        $this->assertCount(60, $long['changes'][0]['detail']);
        $this->assertSame(200, mb_strlen($long['changes'][0]['detail'][0]));
        $this->assertSame([['apply', 'skip'], '', 'Apply', ''], [$long['actions'], $long['note'], $long['apply_label'], $long['fill']], 'the defaults');
    }
}

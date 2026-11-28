<?php

declare(strict_types=1);

namespace App\Test\Engine\DataApi;

use App\Lib\Engine\DataApi\{ApiDescription, DataApis, Filters};
use PHPUnit\Framework\TestCase;

/**
 * A data API described as data (app/Config/data_apis/*.json, docs/data-apis.md): every bundled description passes its check, TED's
 * says what one record is, its coverage, its cost, its paging and limits, an owner and a version; a description that misses a part
 * or names an unknown filter or field type is refused, never half read; its request is built from its own template and filters,
 * exactly as the recorded tapes were asked.
 */
final class ApiDescriptionTest extends TestCase
{
    public function test_every_bundled_description_passes_its_check_and_ted_is_one_of_them(): void
    {
        $all = DataApis::installed()->all();
        $this->assertArrayHasKey('ted', $all);
        $ted = $all['ted'];
        $this->assertSame(['TED', '1.0.0', 'ted.europa.eu'], [$ted->name(), $ted->version(), $ted->pageHost()]);
        $this->assertStringContainsString('public procurement notice', $ted->recordKind());
        $this->assertNotSame('', $ted->owner());
        $this->assertContains('IE', $ted->coverage());
        $this->assertContains('NO', $ted->coverage(), 'the EEA too');
        $this->assertNotContains('US', $ted->coverage());
        $this->assertSame([0, 50, 15000, 250], [$ted->creditsPerCall(), $ted->pageSize(), $ted->maxRecords(), $ted->minIntervalMs()]);
        $this->assertSame(['on' => [429, 500, 502, 503, 504], 'times' => 1, 'backoff_seconds' => 2.0, 'max_wait_seconds' => 30.0], $ted->retry());
        $this->assertSame(['classification', 'buyer_country', 'deadline', 'published', 'notice_type', 'text'], array_keys($ted->filters()));
        $this->assertSame(['classification', 'buyer_country', 'text'], $ted->needsOneOf());
        $this->assertSame('https://ted.europa.eu/en/notice/-/detail/666560-2023', $ted->pageOf(['publication-number' => '666560-2023']));
        $this->assertSame('', $ted->pageOf([]), 'no id, no page');
    }

    public function test_a_description_missing_a_part_or_with_an_unknown_type_is_refused_saying_what(): void
    {
        $good = (array) json_decode((string) file_get_contents(dirname(__DIR__, 3) . '/app/Config/data_apis/ted.json'), true);
        $bad = [
            'format 2' => ['format' => 2] + $good,
            'an id of lower-case letters' => ['id' => 'TED!'] + $good,
            'no owner' => ['owner' => ''] + $good,
            'filter colour has no known type' => ['filters' => $good['filters'] + ['colour' => ['type' => 'rainbow']]] + $good,
            'field size has no known type' => ['fields' => $good['fields'] + ['size' => ['type' => 'shoe', 'from' => ['x']]]] + $good,
            'record.identity names no field' => ['record' => ['identity' => 'nothing'] + $good['record']] + $good,
            'needs_one_of names no filter' => ['request' => ['query' => ['needs_one_of' => ['colour']]] + $good['request']] + $good,
            'an https url' => ['request' => ['url' => 'http://api.example.test'] + $good['request']] + $good,
        ];
        foreach ($bad as $why => $d) {
            try {
                ApiDescription::fromArray($d);
                $this->fail("refused: $why");
            } catch (\InvalidArgumentException $e) {
                $this->assertStringContainsString($why, $e->getMessage());
            }
        }
        $this->assertSame('ted', ApiDescription::fromArray($good)->id());
    }

    public function test_its_request_is_built_from_its_template_exactly_as_the_tapes_were_asked(): void
    {
        $ted = DataApis::installed()->get('ted');
        [$filters] = Filters::check($ted, ['classification' => ['72000000'], 'buyer_country' => 'European Union', 'deadline' => ['from' => '2027-02-01'],
            'notice_type' => ['call_for_tenders']]);
        foreach ([1 => 'it-eu-p1', 2 => 'it-eu-p2'] as $page => $tape) {
            $r = $ted->request($filters, $page);
            $this->assertSame(['POST', 'https://api.ted.europa.eu/v3/notices/search'], [$r['method'], $r['url']]);
            $this->assertSame(TapeTransport::body($tape), json_decode($r['body'], true), "page $page as recorded");
        }
        $this->assertSame('classification-cpv = 72* AND buyer-country IN (AUT BEL BGR CYP CZE DEU DNK EST ESP FIN FRA GRC HRV HUN IRL ITA LTU LUX LVA MLT NLD POL PRT ROU SWE SVN SVK)'
            . ' AND deadline-receipt-tender-date-lot >= 20270201 AND notice-type IN (cn-standard cn-social)', $ted->request($filters, 1)['query']);
        $answer = TapeTransport::answer('it-eu-p1');
        $this->assertSame([50, 61], [count($ted->records($answer)), $ted->total($answer)]);
        $this->assertSame("QUERY_UNKNOWN_FIELD: Unknown search field 'tender-colour' found in expert query", $ted->errorOf(TapeTransport::answer('bad-field')));
        $this->assertSame("SEARCH_EXCEEDS_MAX_LIMIT: Value (300) of parameter 'limit' exceeds maximum allowed value (250)", $ted->errorOf(TapeTransport::answer('limit-over')));
    }

    public function test_the_planner_reads_what_one_record_is_its_coverage_cost_fields_and_each_filter(): void
    {
        $lines = DataApis::installed()->get('ted')->promptLines();
        $this->assertStringStartsWith("- ted: TED, Tenders Electronic Daily, the EU's public procurement notices. One record: a public procurement notice", $lines[0]);
        $this->assertStringContainsString('Free (no credit), up to 50 records a call. Fields: title, buyer, buyer_country, buyer_city, deadline, estimated_value, currency, publication_date, notice_type, cpv, notice_number, link.', $lines[0]);
        $this->assertSame('  filters (at least one of classification, buyer_country, text):', $lines[1]);
        $this->assertStringStartsWith('  - classification: CPV codes of what is bought: a code or its prefix', $lines[2]);
        $this->assertStringContainsString('call_for_tenders (contract notices: calls for tenders, open until their deadline)', implode("\n", $lines));
        $this->assertStringEndsWith('(an object)', $lines[4]);
    }
}

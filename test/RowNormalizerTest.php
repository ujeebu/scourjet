<?php
namespace App\Test;

use App\Lib\Harvester\JobConfig;
use App\Lib\Harvester\RowNormalizer;
use App\Lib\Harvester\Validators\ValidatorRegistry;
use PHPUnit\Framework\TestCase;

class RowNormalizerTest extends TestCase
{
    private function normalizer(): RowNormalizer
    {
        $cfg = JobConfig::fromArray([
            'objective' => 'x',
            'schema' => [
                ['name' => 'name',  'type' => 'string', 'required' => true,  'priority' => 'high'],
                ['name' => 'phone', 'type' => 'phone',  'required' => true,  'priority' => 'high', 'validator' => 'phone:US'],
                ['name' => 'email', 'type' => 'email',  'required' => false, 'priority' => 'low',  'validator' => 'email'],
            ],
            'dedup_key' => ['phone', 'name'],
        ]);
        return new RowNormalizer($cfg, new ValidatorRegistry());
    }

    public function test_normalizes_values_and_sets_dedup_key(): void
    {
        $row = $this->normalizer()->normalize([
            'name' => 'Austin Dental', 'phone' => '(512) 555-0142', 'email' => 'INFO@AUSTIN-DENTAL.EXAMPLE',
        ]);
        $this->assertSame('+15125550142', $row->data['phone']);
        $this->assertSame('info@austin-dental.example', $row->data['email']);
        $this->assertSame([], $row->missingFields);
        $this->assertSame('phone:+15125550142', $row->dedupKey);
        $this->assertEqualsWithDelta(1.0, $row->score, 0.001);
    }

    public function test_invalid_required_field_is_marked_missing(): void
    {
        $row = $this->normalizer()->normalize(['name' => 'Austin Dental', 'phone' => 'junk']);
        $this->assertContains('phone', $row->missingFields);
        $this->assertArrayNotHasKey('phone', $row->data);
        $this->assertLessThan(1.0, $row->score);
    }

    public function test_declarative_rules_field_uses_rule_validator(): void
    {
        $cfg = JobConfig::fromArray([
            'objective' => 'x',
            'schema' => [
                ['name' => 'name', 'type' => 'string', 'required' => true],
                ['name' => 'availability', 'type' => 'string', 'required' => true, 'rules' => ['in' => ['In Stock', 'Out of Stock']]],
            ],
            'dedup_key' => ['name'],
        ]);
        $n = new RowNormalizer($cfg, new ValidatorRegistry());

        $ok = $n->normalize(['name' => 'Widget', 'availability' => 'in stock']);
        $this->assertSame('In Stock', $ok->data['availability'], 'rule normalizes to configured spelling');
        $this->assertSame([], $ok->missingFields);

        $bad = $n->normalize(['name' => 'Widget', 'availability' => 'maybe']);
        $this->assertContains('availability', $bad->missingFields, 'value outside the allowed set is rejected');
    }

    public function test_a_length_rule_on_a_text_field_keeps_titles_without_numbers(): void
    {
        // A search's title "min 5" read as a number of at least 5 emptied every title, and the
        // required title then dropped every row of the search.
        $cfg = JobConfig::fromArray([
            'objective' => 'x',
            'schema' => [
                ['name' => 'title', 'type' => 'string', 'required' => true, 'role' => 'identity', 'rules' => ['min' => 5]],
                ['name' => 'year', 'type' => 'number', 'rules' => ['min' => 2025]],
            ],
        ]);
        $n = new RowNormalizer($cfg, new ValidatorRegistry());

        $row = $n->normalize(['title' => 'Electrochemical corrosion accompanies dendrite growth', 'year' => '2026']);
        $this->assertSame('Electrochemical corrosion accompanies dendrite growth', $row->data['title'] ?? null);
        $this->assertSame([], $row->missingFields);
        $this->assertArrayNotHasKey('year', $n->normalize(['title' => 'Older paper', 'year' => '2021'])->data, 'a number field keeps its numeric bound');
        $this->assertContains('title', $n->normalize(['title' => 'Li'])->missingFields);
    }

    public function test_a_value_outside_a_range_the_request_names_is_kept_for_the_row_to_be_cut(): void
    {
        // "over 100,000 subscribers" is the request's: the row is cut later with its value shown,
        // never kept with the value silently emptied. A rule the request does not name still checks.
        $cfg = JobConfig::fromArray([
            'objective' => 'Channels about cooking with over 100,000 subscribers',
            'schema' => [
                ['name' => 'channel', 'type' => 'string', 'required' => true, 'role' => 'identity', 'rules' => ['min' => 3]],
                ['name' => 'subscribers', 'type' => 'number', 'rules' => ['min' => 100000]],
                ['name' => 'videos', 'type' => 'number', 'rules' => ['min' => 1]],
            ],
        ]);
        $row = (new RowNormalizer($cfg, new ValidatorRegistry()))->normalize(['channel' => 'Kitchen Lab', 'subscribers' => '45.7K', 'videos' => '0']);
        $this->assertSame('45700', $row->data['subscribers'] ?? null, 'a number column holds the number, the page\'s text in raw');
        $this->assertSame('45.7K', $row->provenance['raw']['subscribers'] ?? null);
        $this->assertArrayNotHasKey('videos', $row->data, 'a check the request does not name still empties a value');
    }

    public function test_a_contains_rule_that_only_names_the_column_checks_nothing(): void
    {
        // A drafter wrote "retailer_name must contain 'retailer'": no retailer is called that, and
        // the rule emptied the identity of every listing the search read.
        $cfg = JobConfig::fromArray([
            'objective' => 'x',
            'schema' => [
                ['name' => 'retailer_name', 'type' => 'string', 'required' => true, 'role' => 'identity', 'rules' => ['contains' => 'Retailer']],
                ['name' => 'city', 'type' => 'string', 'rules' => ['contains' => 'Austin']],
            ],
        ]);
        $row = (new RowNormalizer($cfg, new ValidatorRegistry()))->normalize(['retailer_name' => 'GM DEALS', 'city' => 'Dallas']);
        $this->assertSame('GM DEALS', $row->data['retailer_name'] ?? null);
        $this->assertArrayNotHasKey('city', $row->data, 'a contains rule naming a value still checks');
    }

    public function test_typed_field_with_rules_is_normalized_for_the_search_country_before_the_rules(): void
    {
        $cfg = JobConfig::fromArray([
            'objective' => 'x',
            'schema' => [
                ['name' => 'name', 'type' => 'string', 'required' => true],
                ['name' => 'tel', 'type' => 'phone', 'rules' => ['regex' => '^\\+?212[0-9]{8,9}$']],
            ],
            'sources' => ['serp_location' => 'Morocco'],
            'dedup_key' => ['name'],
        ]);
        $n = new RowNormalizer($cfg, new ValidatorRegistry());

        $this->assertSame('+212535652202', $n->normalize(['name' => 'A', 'tel' => '05 35 65 22 02'])->data['tel'] ?? null, 'local form');
        $this->assertSame('+212524495001', $n->normalize(['name' => 'A', 'tel' => '+212 5 24-49 50 01'])->data['tel'] ?? null, 'spaced international form');
        $this->assertArrayNotHasKey('tel', $n->normalize(['name' => 'A', 'tel' => '+33 1 23 45 67 89'])->data, 'the rule still applies');
    }

    public function test_the_rules_own_normalized_form_is_kept_after_the_type_normalization(): void
    {
        $cfg = JobConfig::fromArray([
            'objective' => 'x',
            'schema' => [['name' => 'name', 'type' => 'string', 'required' => true], ['name' => 'mail', 'type' => 'email', 'rules' => ['in' => ['Info@Clinic.test']]]],
            'dedup_key' => ['name'],
        ]);
        $row = (new RowNormalizer($cfg, new ValidatorRegistry()))->normalize(['name' => 'A', 'mail' => ' INFO@clinic.test ']);
        $this->assertSame('Info@Clinic.test', $row->data['mail'] ?? null, 'the allowed spelling, not the type-normalized one');
    }

    public function test_a_country_name_as_location_gives_the_phone_validator_its_region(): void
    {
        $cfg = JobConfig::fromArray([
            'objective' => 'x',
            'schema' => [['name' => 'name', 'type' => 'string', 'required' => true], ['name' => 'tel', 'type' => 'phone', 'validator' => 'phone']],
            'sources' => ['serp_location' => 'Morocco'],
            'dedup_key' => ['name'],
        ]);
        $row = (new RowNormalizer($cfg, new ValidatorRegistry()))->normalize(['name' => 'A', 'tel' => '0522 12 34 56']);
        $this->assertSame('+212522123456', $row->data['tel'] ?? null);
    }

    public function test_a_phone_keeps_the_page_value_and_takes_the_search_country_only_when_nothing_says_otherwise(): void
    {
        $cfg = JobConfig::fromArray([
            'objective' => 'x',
            'schema' => [['name' => 'name', 'type' => 'string', 'required' => true], ['name' => 'tel', 'type' => 'phone', 'validator' => 'phone:MA']],
            'sources' => ['serp_location' => 'Morocco'],
            'dedup_key' => ['name'],
        ]);
        $n = new RowNormalizer($cfg, new ValidatorRegistry());
        $row = $n->normalize(['name' => 'A', 'tel' => '0522 12 34 56'], ['url' => 'https://dir.example.com/x']);
        $this->assertSame('+212522123456', $row->data['tel']);
        $this->assertSame('0522 12 34 56', $row->provenance['raw']['tel'], 'the page value stays in provenance');
        $this->assertSame('0522 12 34 56', $n->normalize(['name' => 'A', 'tel' => '0522 12 34 56'], ['url' => 'https://annuaire.example.fr/x'])->data['tel'], 'a host of another country');
        $this->assertSame('0522 12 34 56', $n->normalize(['name' => 'A', 'tel' => '0522 12 34 56'], ['url' => 'https://dir.example.com/x', 'page_countries' => ['FR']])->data['tel'], "the page's own address elsewhere");
        $this->assertSame('+33545694555', $n->normalize(['name' => 'A', 'tel' => '+33 5 45 69 45 55'])->data['tel'] ?? null, 'another country is never dropped');
        $this->assertArrayNotHasKey('raw', $n->normalize(['name' => 'A', 'tel' => '+212522123456'])->provenance, 'nothing to keep when the value is as written');
    }

    /**
     * A phone that is no valid number (a directory's number cut short, a fragment of a company's registration number) is
     * no value of the row: its cell stays empty and its provenance says what was read and why, as a masked value's does.
     * Never repaired. Made-up fixtures; the two refused values are the live check's own shapes.
     */
    public function test_a_phone_that_is_no_valid_number_is_refused_and_noted(): void
    {
        $cfg = JobConfig::fromArray([
            'objective' => 'web agencies in France',
            'schema' => [['name' => 'name', 'type' => 'string', 'required' => true], ['name' => 'phone', 'type' => 'phone', 'validator' => 'phone:FR']],
            'sources' => ['serp_location' => 'France'],
            'dedup_key' => ['name'],
        ]);
        $n = new RowNormalizer($cfg, new ValidatorRegistry());
        foreach (['+3130318', '273 455 0003'] as $bad) {
            $row = $n->normalize(['name' => 'Agence A', 'phone' => $bad], ['url' => 'https://dir.example.com/agence-a']);
            $this->assertArrayNotHasKey('phone', $row->data, "$bad: not kept");
            $this->assertSame(['value' => $bad, 'why' => \App\Lib\Harvester\Validators\PhoneValidator::INVALID], $row->provenance['not_a_phone']['phone'] ?? null, "$bad: noted");
        }
        $ok = $n->normalize(['name' => 'Agence A', 'phone' => '01 87 20 00 19']);
        $this->assertSame('+33187200019', $ok->data['phone'] ?? null, 'a valid local number of the search country');
        $this->assertArrayNotHasKey('not_a_phone', $ok->provenance);
    }

    public function test_a_phone_column_without_a_check_or_with_rules_refuses_no_valid_number_too(): void
    {
        $cfg = JobConfig::fromArray([
            'objective' => 'x',
            'schema' => [['name' => 'name', 'type' => 'string', 'required' => true], ['name' => 'tel', 'type' => 'phone'],
                ['name' => 'mobile', 'type' => 'phone', 'rules' => ['regex' => '^\\+?[0-9 ]+$']]],
            'sources' => ['serp_location' => 'France'],
            'dedup_key' => ['name'],
        ]);
        $row = (new RowNormalizer($cfg, new ValidatorRegistry()))->normalize(['name' => 'A', 'tel' => '+3130318', 'mobile' => '+3130318']);
        $this->assertArrayNotHasKey('tel', $row->data, 'a phone column without a named check');
        $this->assertArrayNotHasKey('mobile', $row->data, 'a rule never takes back what the phone check refused');
        $kept = (new RowNormalizer($cfg, new ValidatorRegistry()))->normalize(['name' => 'A', 'tel' => '01 87 20 00 19']);
        $this->assertSame('01 87 20 00 19', $kept->data['tel'] ?? null, 'a valid number in a column without a check stays as written');
    }

    public function test_the_canaries_phone_forms_still_pass(): void
    {
        $ma = new RowNormalizer(JobConfig::fromArray(['objective' => 'dentists in Morocco',
            'schema' => [['name' => 'name', 'type' => 'string', 'required' => true], ['name' => 'phone_number', 'type' => 'phone', 'validator' => 'phone:MA']],
            'sources' => ['serp_location' => 'Morocco'], 'dedup_key' => ['name']]), new ValidatorRegistry());
        foreach (['0522 36 08 90' => '+212522360890', '05 22 23 49 05' => '+212522234905', '06 61 22 33 44' => '+212661223344',
                  '+212 5 22-33 44 55' => '+212522334455', '+212 (0)5 22 36 08 90' => '+212522360890', '00212522360890' => '+212522360890'] as $in => $out) {
            $this->assertSame($out, $ma->normalize(['name' => 'A', 'phone_number' => $in])->data['phone_number'] ?? null, "Moroccan: $in");
        }
        $fr = new RowNormalizer(JobConfig::fromArray(['objective' => 'agences web en France',
            'schema' => [['name' => 'name', 'type' => 'string', 'required' => true], ['name' => 'telephone', 'type' => 'phone', 'validator' => 'phone:FR']],
            'sources' => ['serp_location' => 'France'], 'dedup_key' => ['name']]), new ValidatorRegistry());
        foreach (['01 53 05 56 11' => '+33153055611', '06.52.35.55.56' => '+33652355556', '+33 (0)4 91 35 70 00' => '+33491357000',
                  '+33 1 87 20 00 19' => '+33187200019', '09 70 70 79 39' => '+33970707939'] as $in => $out) {
            $this->assertSame($out, $fr->normalize(['name' => 'A', 'telephone' => $in])->data['telephone'] ?? null, "French: $in");
        }
    }

    /** Build a normalizer whose schema has a required url/website field. */
    private function websiteNormalizer(): RowNormalizer
    {
        $cfg = JobConfig::fromArray([
            'objective' => 'tools and their site',
            'schema' => [
                ['name' => 'name',    'type' => 'string', 'required' => true],
                ['name' => 'website', 'type' => 'url',    'required' => true],
            ],
            'dedup_key' => ['name'],
        ]);
        return new RowNormalizer($cfg, new ValidatorRegistry());
    }

    public function test_external_detail_link_promoted_into_empty_website(): void
    {
        // Extracted from a roundup article (host A) that links out to the tool's own site (host B).
        $row = $this->websiteNormalizer()->normalize(
            ['name' => 'ZenRows'],
            ['url' => 'https://www.scrapingbee.com/blog/web-scraping-tools/', 'detail_url' => 'https://www.zenrows.com/'],
        );
        $this->assertSame('https://www.zenrows.com/', $row->data['website'], 'external detail link fills the required website');
        $this->assertSame([], $row->missingFields, 'row is now complete, not dropped');
    }

    public function test_same_host_detail_link_not_promoted(): void
    {
        // A directory profile link (same host as the listing) is NOT the entity's own site.
        $row = $this->websiteNormalizer()->normalize(
            ['name' => 'Dr Smith'],
            ['url' => 'https://dabadoc.com/dentists/casablanca', 'detail_url' => 'https://dabadoc.com/profile/dr-smith'],
        );
        $this->assertArrayNotHasKey('website', $row->data, 'same-host profile link must not be promoted as the website');
        $this->assertContains('website', $row->missingFields);
    }

    public function test_a_website_that_is_a_social_or_platform_profile_is_no_website(): void
    {
        // A maps place gives an Instagram link, another a booking platform's page for the entity.
        $row = $this->websiteNormalizer()->normalize(['name' => 'Lagoon Studio', 'website' => 'https://instagram.com/lagoon_studio?igshid=YmMy'],
            ['source' => 'maps', 'url' => 'https://maps.google.com/?cid=1']);
        $this->assertArrayNotHasKey('website', $row->data);
        $this->assertSame(['website' => ['value' => 'https://instagram.com/lagoon_studio?igshid=YmMy', 'reason' => 'social_link']], $row->provenance['not_own_site'] ?? null);

        $row = $this->websiteNormalizer()->normalize(['name' => 'Dr Ann LEE'],
            ['url' => 'https://www.listing.example/dentists', 'detail_url' => 'https://bookings.example/rendez-vous/docteurs/12345']);
        $this->assertArrayNotHasKey('website', $row->data, 'a profile on another platform is promoted as no website');

        $row = $this->websiteNormalizer()->normalize(['name' => 'Lagoon Studio', 'website' => 'https://www.lagoon-studio.example/']);
        $this->assertSame('https://www.lagoon-studio.example/', $row->data['website']);
        $this->assertArrayNotHasKey('not_own_site', $row->provenance);
    }

    public function test_a_link_to_the_entrys_own_page_is_never_the_link_the_reader_gave_beside_it(): void
    {
        // A show's own site next to its name on a roundup is no link to its channel: only a website takes it.
        $cfg = JobConfig::fromArray(['objective' => 'Video channels', 'schema' => [
            ['name' => 'channel_name', 'type' => 'string', 'required' => true, 'role' => 'identity'],
            ['name' => 'channel_link', 'type' => 'url'],
        ]]);
        $row = (new RowNormalizer($cfg, new ValidatorRegistry()))->normalize(['channel_name' => 'Her Money'],
            ['url' => 'https://roundup.example/best-shows', 'detail_url' => 'https://hermoney.example/']);
        $this->assertArrayNotHasKey('channel_link', $row->data);
    }

    public function test_a_doi_gives_the_papers_link_when_no_page_did(): void
    {
        $cfg = JobConfig::fromArray(['objective' => 'Papers', 'schema' => [
            ['name' => 'title', 'type' => 'string', 'required' => true, 'role' => 'identity'],
            ['name' => 'doi', 'type' => 'string', 'rules' => ['regex' => '^10\\.[0-9]{4,}/[^\\s]+$']],
            ['name' => 'url', 'type' => 'url', 'validator' => 'url'],
        ]]);
        $n = new RowNormalizer($cfg, new ValidatorRegistry());
        $row = $n->normalize(['title' => 'A paper', 'doi' => '10.1007/s11581-026-07582-0']);
        $this->assertSame('https://doi.org/10.1007/s11581-026-07582-0', $row->data['url'] ?? null);
        $this->assertSame('identifier', $row->provenance['derived']['url'] ?? null);

        $this->assertSame('https://pub.example/a', $n->normalize(['title' => 'A paper', 'doi' => '10.1007/x1', 'url' => 'https://pub.example/a'])->data['url'], 'a page\'s own link wins');
        $this->assertArrayNotHasKey('url', $n->normalize(['title' => 'A paper', 'doi' => 'not a doi'])->data);
    }

    public function test_a_home_page_is_no_link_to_an_entrys_own_page(): void
    {
        // A show's site or a platform's front page given as a channel's link: no page of the channel.
        $cfg = JobConfig::fromArray(['objective' => 'Video channels', 'schema' => [
            ['name' => 'channel_name', 'type' => 'string', 'required' => true, 'role' => 'identity'],
            ['name' => 'channel_link', 'type' => 'url', 'validator' => 'url'],
        ]]);
        $n = new RowNormalizer($cfg, new ValidatorRegistry());
        $row = $n->normalize(['channel_name' => 'Her Money', 'channel_link' => 'https://hermoney.example']);
        $this->assertArrayNotHasKey('channel_link', $row->data);
        $this->assertSame(['channel_link' => ['value' => 'https://hermoney.example', 'reason' => 'home_page']], $row->provenance['not_own_page'] ?? null);
        $this->assertArrayNotHasKey('channel_link', $n->normalize(['channel_name' => 'Retired Now', 'channel_link' => 'https://videos.example/'])->data);
        $this->assertSame('https://videos.example/@alpha', $n->normalize(['channel_name' => 'Alpha', 'channel_link' => 'https://videos.example/@alpha'])->data['channel_link'] ?? null);
    }

    public function test_a_pay_column_keeps_its_yearly_or_hourly_amount_whatever_the_drafter_names_it(): void
    {
        // A job's pay recurs by nature: a column named for it keeps "$130K a year" whatever its name, though the
        // request names no salary (the remote PHP jobs request; live drafts named it salary, salary_min, salary_max).
        $jobs = static fn(string $column): RowNormalizer => new RowNormalizer(JobConfig::fromArray(['objective' => "Find remote PHP jobs that require or prefer a master's degree",
            'schema' => [['name' => 'job_title', 'type' => 'string', 'required' => true, 'role' => 'identity'], ['name' => $column, 'type' => 'price']]]), new ValidatorRegistry());
        foreach (['compensation', 'total_compensation', 'pay', 'base_pay', 'remuneration', 'earnings', 'income', 'stipend', 'hourly_rate', 'salary'] as $column) {
            $row = $jobs($column)->normalize(['job_title' => 'Senior PHP Developer', $column => '$130K a year']);
            $this->assertSame('130000', $row->data[$column] ?? null, "$column keeps a yearly amount");
            $this->assertArrayNotHasKey('price_basis', $row->provenance, $column);
        }
        $this->assertSame('45', $jobs('pay')->normalize(['job_title' => 'PHP Contractor', 'pay' => '$45/hr'])->data['pay'] ?? null, 'an hourly amount is kept');
        $this->assertSame('4000', $jobs('stipend')->normalize(['job_title' => 'PHP Intern', 'stipend' => '$4,000 a month'])->data['stipend'] ?? null, 'a monthly stipend is kept');
        // A plain product price column still keeps a contract's monthly price out, even when the request says "pay" as a verb.
        foreach (['Collect prices of the iPhone 17 Pro 256 GB from major US and UK retailers', 'Where to pay the least for an iPhone 17 Pro 256 GB'] as $objective) {
            $shop = new RowNormalizer(JobConfig::fromArray(['objective' => $objective, 'schema' => [
                ['name' => 'retailer', 'type' => 'string', 'required' => true, 'role' => 'identity'], ['name' => 'price', 'type' => 'price']]]), new ValidatorRegistry());
            $row = $shop->normalize(['retailer' => 'Verizon', 'price' => '$30.55/mo']);
            $this->assertArrayNotHasKey('price', $row->data, $objective);
            $this->assertSame(['value' => '$30.55/mo', 'basis' => 'month'], $row->provenance['price_basis']['price'] ?? null, $objective);
        }
    }

    public function test_a_names_markup_and_its_pages_note_are_no_part_of_it_and_the_pages_text_is_kept(): void
    {
        $cfg = JobConfig::fromArray(['objective' => 'Michelin-starred restaurants in Copenhagen', 'schema' => [
            ['name' => 'Name', 'type' => 'string', 'required' => true, 'role' => 'identity'],
            ['name' => 'Michelin stars', 'type' => 'string'],
        ]]);
        $n = new RowNormalizer($cfg, new ValidatorRegistry());
        $row = $n->normalize(['Name' => "Kadeau _\u{2013} ny_", 'Michelin stars' => '_3_']);
        $this->assertSame('Kadeau', $row->data['Name'], 'the list\'s "new" note is not the name');
        $this->assertSame("Kadeau _\u{2013} ny_", $row->provenance['raw']['Name'] ?? null, 'as the page wrote it');
        $this->assertSame('_3_', $row->data['Michelin stars'], 'only the name is cleaned');
        // A bold name is no masked one ("**" is no run of mask characters there).
        $bold = $n->normalize(['Name' => '**Geranium**']);
        $this->assertSame('Geranium', $bold->data['Name'] ?? null);
        $this->assertArrayNotHasKey('masked_identity', $bold->provenance);
        // A name with nothing to take out keeps no page form.
        $this->assertArrayNotHasKey('raw', $n->normalize(['Name' => 'camelot_py'])->provenance);
    }
}

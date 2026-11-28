<?php
namespace Test\Entity;

use App\Lib\Harvester\Domain\DatasetRow;
use App\Lib\Harvester\Entity\{EntityIndex, EntityResolver, MatchResult, Normalizer};
use PHPUnit\Framework\TestCase;

/**
 * A schema that names more than one column as what a row is (a company and its decision maker,
 * a tender's title and its buyer, a brand and its model): two rows whose other such columns, both
 * filled, name different things are two rows, whatever key they share. Fixtures are made up.
 */
final class OtherIdentityColumnsTest extends TestCase
{
    private const LEADS = [
        ['name' => 'company_name', 'type' => 'string', 'role' => 'identity', 'required' => true],
        ['name' => 'website', 'type' => 'url', 'role' => 'meta'],
        ['name' => 'decision_maker_name', 'type' => 'string', 'role' => 'identity'],
        ['name' => 'decision_maker_title', 'type' => 'string', 'role' => 'value'],
        ['name' => 'email', 'type' => 'email', 'role' => 'contact'],
    ];

    private const TENDERS = [
        ['name' => 'tender_title', 'type' => 'string', 'role' => 'identity', 'required' => true],
        ['name' => 'buyer', 'type' => 'string', 'role' => 'identity'],
        ['name' => 'estimated_value', 'type' => 'number', 'role' => 'value'],
        ['name' => 'closing_date', 'type' => 'date', 'role' => 'value'],
    ];

    private static function resolver(array $schema): EntityResolver
    {
        return new EntityResolver($schema, new Normalizer(), [], false);
    }

    public function test_two_people_of_one_company_are_two_rows_on_any_key(): void
    {
        foreach (['Quillpad Labs' => 'https://quillpadlabs.example', 'Quillpad' => 'https://getquill.example'] as $company => $site) {
            $r = self::resolver(self::LEADS);
            $r->add('a', ['company_name' => $company, 'website' => $site, 'decision_maker_name' => 'Ana Ruiz', 'decision_maker_title' => 'CTO']);
            $m = $r->match(['company_name' => $company, 'website' => $site, 'decision_maker_name' => 'Omar Haddad', 'decision_maker_title' => 'CEO']);
            $this->assertNotSame(MatchResult::MERGE, $m->kind, $company);
            // The same person, written with an initial, or a row naming no one: one row.
            $this->assertSame(MatchResult::MERGE, $r->match(['company_name' => $company, 'website' => $site, 'decision_maker_name' => 'A. Ruiz'])->kind, $company);
            $this->assertSame(MatchResult::MERGE, $r->match(['company_name' => $company, 'website' => $site])->kind, $company);
        }
    }

    public function test_a_duplicate_key_the_user_set_still_merges_on_its_own(): void
    {
        $r = new EntityResolver(self::LEADS, new Normalizer(), ['company_name'], true);
        $r->add('a', ['company_name' => 'Quillpad', 'decision_maker_name' => 'Ana Ruiz']);
        $this->assertSame(MatchResult::MERGE, $r->match(['company_name' => 'Quillpad', 'decision_maker_name' => 'Omar Haddad'])->kind);
    }

    public function test_a_word_most_values_of_the_column_hold_tells_nothing_apart(): void
    {
        // Most buyers' names hold the country; a buyer written as the country alone names no one to compare.
        $rows = [];
        $buyers = ['Health Northland', 'Revenue Agency of Northland', 'Shared Services Northland', 'Fisheries and Oceans Northland', 'Environment Northland',
            'Statistics Northland', 'Transport Northland', 'Justice Northland'];
        foreach ($buyers as $i => $b) {
            $rows[] = new DatasetRow("r$i", 'd1', 1, ['tender_title' => "Project number $i", 'buyer' => $b], [], [], 50, 'pending', null, "raw:$i");
        }
        $index = EntityIndex::emptyFor($rows, self::TENDERS, null);
        foreach ($rows as $row) { $index->addRow($row); }
        $index->add('x', ['tender_title' => 'Customer Identity Solution', 'buyer' => 'Coastal Insurance Corporation', 'closing_date' => '2026-12-04']);
        $this->assertSame(MatchResult::MERGE, $index->match(['tender_title' => 'Customer Identity Solution', 'buyer' => 'Northland', 'closing_date' => '2026-12-04'])->kind);
        // Two departments' projects of one title are two rows.
        $index->add('y', ['tender_title' => 'Email Transformation Initiative', 'buyer' => 'Health Northland', 'closing_date' => '2017-05-30']);
        $this->assertNotSame(MatchResult::MERGE, $index->match(['tender_title' => 'Email Transformation Initiative', 'buyer' => 'Employment and Social Development Northland', 'closing_date' => '2017-05-30'])->kind);
    }

    public function test_an_identifier_an_own_page_or_an_email_that_agrees_is_never_overruled(): void
    {
        // A paper's authors as an identity column: written in full and as initials with "et al.", one DOI.
        $papers = [['name' => 'title', 'type' => 'string', 'role' => 'identity'], ['name' => 'authors', 'type' => 'string', 'role' => 'identity'],
            ['name' => 'doi', 'type' => 'string', 'role' => 'value']];
        $r = self::resolver($papers);
        $r->add('a', ['title' => 'A roadmap for solid electrolytes', 'authors' => 'Florian Strauss, Torsten Brezesinski, Yi Huang', 'doi' => '10.1088/2752-5724/ae5120']);
        $this->assertSame(MatchResult::MERGE, $r->match(['title' => 'A roadmap for solid electrolytes', 'authors' => 'Wholly Other, Someone Else', 'doi' => '10.1088/2752-5724/ae5120'])->kind,
            'the DOI agrees: the authors as read are no reason to keep two rows');
        $this->assertSame(MatchResult::MERGE, $r->match(['title' => 'A roadmap for solid electrolytes', 'authors' => 'F. Strauss, T. Brezesinski et al.'])->kind,
            'initials and a truncation mark name the same authors');
        // One email: one decision maker, whatever the name was read as.
        $r = self::resolver(self::LEADS);
        $r->add('a', ['company_name' => 'Quillpad Labs', 'decision_maker_name' => 'Ana Ruiz', 'email' => 'ana@quillpadlabs.example']);
        $this->assertSame(MatchResult::MERGE, $r->match(['company_name' => 'Quillpad Labs', 'decision_maker_name' => 'Head of Data', 'email' => 'ana@quillpadlabs.example'])->kind);
    }

    public function test_guessed_roles_units_and_placeholders_tell_nothing_apart(): void
    {
        // A column the schema gives no role is never compared, whatever its name.
        $guessed = [['name' => 'company_name', 'type' => 'string', 'role' => 'identity'], ['name' => 'website', 'type' => 'url', 'role' => 'meta'],
            ['name' => 'contact_name', 'type' => 'string']];
        $r = self::resolver($guessed);
        $r->add('a', ['company_name' => 'Quillpad Labs', 'website' => 'https://quillpadlabs.example', 'contact_name' => 'Ana Ruiz']);
        $this->assertSame(MatchResult::MERGE, $r->match(['company_name' => 'Quillpad Labs', 'website' => 'https://quillpadlabs.example', 'contact_name' => 'Omar Haddad'])->kind);
        // A size in two units, and a placeholder, name nothing to compare.
        $tv = [['name' => 'model', 'type' => 'string', 'role' => 'identity'], ['name' => 'screen_size', 'type' => 'string', 'role' => 'identity'], ['name' => 'website', 'type' => 'url', 'role' => 'meta']];
        $r = self::resolver($tv);
        $r->add('a', ['model' => 'Lumora QX90F', 'screen_size' => '65 inches', 'website' => 'https://lumora.example']);
        $this->assertSame(MatchResult::MERGE, $r->match(['model' => 'Lumora QX90F', 'screen_size' => '164 cm', 'website' => 'https://lumora.example'])->kind);
        $r = self::resolver(self::LEADS);
        $r->add('a', ['company_name' => 'Quillpad Labs', 'website' => 'https://quillpadlabs.example', 'decision_maker_name' => 'N/A']);
        $this->assertSame(MatchResult::MERGE, $r->match(['company_name' => 'Quillpad Labs', 'website' => 'https://quillpadlabs.example', 'decision_maker_name' => 'Ana Ruiz'])->kind);
    }

    public function test_a_code_inside_a_name_is_no_identifier_and_a_role_mailbox_is_the_places(): void
    {
        // Two departments' tenders whose titles share a product's code (row 66046b9e21038da7: S/4HANA): two rows.
        $r = self::resolver(self::TENDERS);
        $r->add('a', ['tender_title' => 'Revenue Ledger – Conversion to S/4HANA Project', 'buyer' => 'Revenue Agency', 'estimated_value' => 12100000]);
        $this->assertNotSame(MatchResult::MERGE, $r->match(['tender_title' => 'S4HANA (planned)', 'buyer' => 'Health Department'])->kind);
        // The same tender read twice, its buyer written the same way: one row on that code.
        $this->assertSame(MatchResult::MERGE, $r->match(['tender_title' => 'S4HANA (planned)', 'buyer' => 'Revenue Agency'])->kind);
        // A role mailbox two people answer keeps them apart, like the website; a person's own email that agrees merges.
        $r = self::resolver(self::LEADS);
        $r->add('a', ['company_name' => 'Quillpad Labs', 'decision_maker_name' => 'Ana Ruiz', 'email' => 'info@quillpadlabs.example']);
        $this->assertNotSame(MatchResult::MERGE, $r->match(['company_name' => 'Quillpad Labs', 'decision_maker_name' => 'Omar Haddad', 'email' => 'info@quillpadlabs.example'])->kind);
        $this->assertSame(MatchResult::MERGE, $r->match(['company_name' => 'Quillpad Labs', 'decision_maker_name' => 'A. Ruiz', 'email' => 'info@quillpadlabs.example'])->kind);
        $this->assertTrue(\App\Lib\Harvester\Entity\MatchVocabulary::isRoleMailbox('Sales2@quillpadlabs.example'));
        $this->assertFalse(\App\Lib\Harvester\Entity\MatchVocabulary::isRoleMailbox('ana.ruiz@quillpadlabs.example'));
    }

    public function test_measures_are_compared_by_amount_and_more_placeholders_name_nothing(): void
    {
        $tv = [['name' => 'model', 'type' => 'string', 'role' => 'identity'], ['name' => 'screen_size', 'type' => 'string', 'role' => 'identity'], ['name' => 'website', 'type' => 'url', 'role' => 'meta']];
        $r = self::resolver($tv);
        $r->add('a', ['model' => 'Lumora QX90F', 'screen_size' => '65 inches', 'website' => 'https://lumora.example']);
        $this->assertNotSame(MatchResult::MERGE, $r->match(['model' => 'Lumora QX90F', 'screen_size' => '55 inches', 'website' => 'https://lumora.example'])->kind, 'two sizes');
        $this->assertSame(MatchResult::MERGE, $r->match(['model' => 'Lumora QX90F', 'screen_size' => '164 cm', 'website' => 'https://lumora.example'])->kind, 'one size, two units');
        $this->assertSame(MatchResult::MERGE, $r->match(['model' => 'Lumora QX90F', 'screen_size' => '65-inch', 'website' => 'https://lumora.example'])->kind);
        $this->assertSame(MatchResult::MERGE, $r->match(['model' => 'Lumora QX90F', 'screen_size' => '1.2 kg', 'website' => 'https://lumora.example'])->kind, 'another dimension tells nothing');
        $this->assertSame(['length', 165.1], \App\Lib\Harvester\Entity\MatchVocabulary::measure('65"'));
        $this->assertNull(\App\Lib\Harvester\Entity\MatchVocabulary::measure('65 parsecs'));
        foreach (['Not listed', 'not disclosed', 'Non indiqué', 'nicht angegeben'] as $placeholder) {
            $r = self::resolver(self::LEADS);
            $r->add('a', ['company_name' => 'Quillpad Labs', 'website' => 'https://quillpadlabs.example', 'decision_maker_name' => $placeholder]);
            $this->assertSame(MatchResult::MERGE, $r->match(['company_name' => 'Quillpad Labs', 'website' => 'https://quillpadlabs.example', 'decision_maker_name' => 'Ana Ruiz'])->kind, $placeholder);
        }
    }

    public function test_one_model_written_two_ways_is_one_row_and_two_models_are_two(): void
    {
        $schema = [['name' => 'brand', 'type' => 'string', 'role' => 'identity'], ['name' => 'model', 'type' => 'string', 'role' => 'identity'],
            ['name' => 'screen_size', 'type' => 'string', 'role' => 'identity'], ['name' => 'website', 'type' => 'url', 'role' => 'meta']];
        $r = self::resolver($schema);
        $r->add('a', ['brand' => 'Lumora', 'model' => 'QX90F', 'screen_size' => '65-inch', 'website' => 'https://lumora.example']);
        // A list of sizes holding its size, the model with words of its own around the same code.
        $this->assertSame(MatchResult::MERGE, $r->match(['brand' => 'Lumora', 'model' => 'QX90F', 'screen_size' => '55, 65, 77 inches', 'website' => 'https://lumora.example'])->kind);
        $this->assertSame(MatchResult::MERGE, $r->match(['brand' => 'Lumora', 'model' => 'QX90F OLED TV', 'screen_size' => '65"', 'website' => 'https://lumora.example'])->kind);
        $this->assertNotSame(MatchResult::MERGE, $r->match(['brand' => 'Lumora', 'model' => 'Vista 6 OLED', 'screen_size' => '65', 'website' => 'https://lumora.example'])->kind);
    }
}

<?php
namespace App\Test\Entity;

use App\Lib\Harvester\Entity\{EntityKeys, EntityResolver, MatchResult, NameMarks, Normalizer};
use PHPUnit\Framework\TestCase;

/** The page's markup and its notes taken out of a name, and what is left as written (NameMarks, app/Config/name_marks.json). */
final class NameMarksTest extends TestCase
{
    public function test_emphasis_around_words_is_markup(): void
    {
        $this->assertSame('Noma', NameMarks::strip('**Noma**'));
        $this->assertSame('Kadeau', NameMarks::strip('_Kadeau_'));
        $this->assertSame('Alchemist', NameMarks::strip('*Alchemist*'));
        $this->assertSame('Bistro Lupa', NameMarks::strip('__Bistro__ Lupa'));
        $this->assertSame('The Samuel', NameMarks::strip('The *Samuel*'));
        $this->assertSame('Geranium', NameMarks::strip('***Geranium***'), 'bold and italic at once');
        $this->assertSame('Jean-Luc Bistro', NameMarks::strip('Jean-_Luc_ Bistro'));
    }

    public function test_an_emphasised_note_written_last_after_a_dash_is_the_pages_not_the_names(): void
    {
        $this->assertSame('Kadeau', NameMarks::strip("Kadeau _\u{2013} ny_"), 'the dash inside the emphasis');
        $this->assertSame('Lille Mølle', NameMarks::strip("Lille Mølle _\u{2013} ny_"));
        $this->assertSame('Aure', NameMarks::strip('Aure - *new*'), 'the dash before it');
        $this->assertSame('Esse', NameMarks::strip("Esse \u{2014} **nouveau**"));
        $this->assertSame('Koan', NameMarks::strip("**Koan** _\u{2013} closed_"));
    }

    public function test_a_name_the_marks_are_part_of_stays_as_written(): void
    {
        foreach (['camelot_py', 'pdf_table_extract', 'M*A*S*H', 'C++ Builder', 'J***n', 'Yahoo!', '5 * 3 Bar'] as $name) {
            $this->assertSame($name, NameMarks::strip($name), $name);
        }
        // A dash with no emphasis is part of a name, and so is an emphasised word the name ends with when no dash comes before it.
        $this->assertSame("Hotel Arts \u{2013} Spa", NameMarks::strip("Hotel Arts \u{2013} Spa"));
        $this->assertSame('Restaurant Kokkeriet', NameMarks::strip('Restaurant *Kokkeriet*'));
        $this->assertSame('Jean-Luc', NameMarks::strip('Jean-*Luc*'), 'a hyphen inside a word is no note\'s dash');
        // Nothing is left once the note is out: the name stays as written, its markup out.
        $this->assertSame("\u{2013} ny", NameMarks::strip("_\u{2013} ny_"));
        $this->assertSame('', NameMarks::strip('  '));
    }

    public function test_a_name_stored_with_its_marks_is_matched_without_them(): void
    {
        $schema = [['name' => 'Name', 'type' => 'string', 'role' => 'identity'], ['name' => 'Address', 'type' => 'string', 'role' => 'contact']];
        $this->assertSame(['koan'], EntityKeys::of(['Name' => "**Koan** _\u{2013} ny_"], $schema, new Normalizer())->identity);
        // A row stored before names were cleaned, in a search of Copenhagen: one name in one place (EntityResolver::sameNameInPlace).
        $r = new EntityResolver($schema, new Normalizer(['DK']), [], false, ['kind_words' => ['restaurant'], 'city' => ['copenhagen']]);
        $r->add('kadeau', ['Name' => 'Kadeau', 'Address' => 'Wildersgade 10B, 1408 København, Denmark']);
        $m = $r->match(['Name' => "Kadeau _\u{2013} ny_"]);
        $this->assertSame(MatchResult::MERGE, $m->kind);
        $this->assertSame('kadeau', $m->rowId);
    }
}

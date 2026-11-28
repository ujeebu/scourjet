<?php
namespace App\Test\Validators;

use App\Lib\Harvester\Validators\PublicationDates;
use PHPUnit\Framework\TestCase;

/** Which date columns hold an entity's publication or posting date (vocabulary as data, app/Config/publication_words.json). */
final class PublicationDatesTest extends TestCase
{
    public function test_a_date_column_named_for_its_publication_or_a_plain_date_column_of_a_request_about_published_entities(): void
    {
        $this->assertSame(['date'], PublicationDates::columns(['headline' => 'string', 'date' => 'date'], 'Collect news articles about tidal power published in the last 30 days'));
        $this->assertSame([], PublicationDates::columns(['name' => 'string', 'date' => 'date'], 'Collect tech conferences in 2027 with their dates'), 'a plain date of a request about no publication');
        $this->assertSame(['posted_on'], PublicationDates::columns(['title' => 'string', 'posted_on' => 'date', 'start_date' => 'date'], 'Collect data engineer jobs in Lyon'));
        $this->assertSame([], PublicationDates::columns(['name' => 'string', 'start_date' => 'date'], 'Collect events published on a calendar'), 'a start date is no publication date');
        $this->assertSame([], PublicationDates::columns(['title' => 'string', 'posted' => 'string'], 'jobs posted this week'), 'date columns only');
    }

    public function test_other_languages_name_it_too(): void
    {
        $this->assertSame(['date'], PublicationDates::columns(['titre' => 'string', 'date' => 'date'], 'Articles sur l\'énergie marémotrice publiés ces 30 derniers jours'));
        $this->assertSame(['date_de_publication'], PublicationDates::columns(['titre' => 'string', 'date_de_publication' => 'date'], 'Articles sur l\'énergie marémotrice'));
        $this->assertSame(['公開日'], PublicationDates::columns(['見出し' => 'string', '公開日' => 'date'], '潮力発電のニュース記事'));
        $this->assertSame(['التاريخ'], PublicationDates::columns(['العنوان' => 'string', 'التاريخ' => 'date'], 'مقالات عن طاقة المد المنشورة في آخر 30 يوما'));
    }
}

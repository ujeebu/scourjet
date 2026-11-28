<?php
namespace App\Test\Language;

use App\Lib\Harvester\Language\LanguageGuess;
use PHPUnit\Framework\TestCase;

final class LanguageGuessTest extends TestCase
{
    public function test_a_script_of_one_language_is_that_language(): void
    {
        $this->assertSame('ar', LanguageGuess::of('أطباء الأسنان في الدار البيضاء مع الهاتف'));
        $this->assertSame('ja', LanguageGuess::of('東京の歯医者、電話番号付き'));
        $this->assertSame('ja', LanguageGuess::of('カフェ 渋谷'));
        $this->assertSame('zh', LanguageGuess::of('北京的牙医'));
        $this->assertSame('ko', LanguageGuess::of('서울 치과 전화번호'));
        $this->assertSame('ru', LanguageGuess::of('Стоматологи в Москве'));
    }

    public function test_a_latin_text_is_the_one_language_its_marks_name_else_none(): void
    {
        $this->assertSame('fr', LanguageGuess::of('Cabinets d\'expertise comptable à Lyon, très bien notés, cœur de ville'));
        $this->assertSame('es', LanguageGuess::of('Dentistas en España con teléfono'));
        $this->assertSame('de', LanguageGuess::of('Zahnärzte in München mit Straße'));
        $this->assertNull(LanguageGuess::of('Dentists in Morocco with phone and website'), 'no mark: no guess (the drafter tells, else the search language)');
        $this->assertNull(LanguageGuess::of('Café in Lisbon'), 'one shared mark: a tie, no guess');
        $this->assertNull(LanguageGuess::of('2026 1234'));
    }

    public function test_a_query_is_in_one_of_the_searchs_languages_or_none(): void
    {
        $this->assertSame('ar', LanguageGuess::ofQuery('طبيب أسنان', ['fr', 'ar']));
        $this->assertSame('pt-BR', LanguageGuess::ofQuery('dentistas São Paulo', ['pt-BR', 'en']));
        $this->assertNull(LanguageGuess::ofQuery('東京 歯医者', ['fr', 'ar']));
        // Changed on purpose (M1b): a query in Latin letters in a search with one language written in them is that language.
        $this->assertSame('fr', LanguageGuess::ofQuery('dentist Casablanca', ['fr', 'ar']));
    }

    public function test_a_query_in_latin_letters_is_in_the_one_language_of_the_search_written_in_them(): void
    {
        $this->assertSame('fr', LanguageGuess::ofQuery('salons professionnels Casablanca 2027', ['ar', 'fr']), 'no mark tells, but the search writes only French in Latin letters');
        $this->assertSame('en', LanguageGuess::ofQuery('Tokyo trade fairs 2027', ['ja', 'en']));
        $this->assertNull(LanguageGuess::ofQuery('dentists Casablanca', ['en', 'fr', 'ar']), 'two languages in Latin letters: the marks must tell');
        $this->assertNull(LanguageGuess::ofQuery('東京 展示会 2027', ['ja', 'en']), 'Han alone is no Latin query');
        $this->assertNull(LanguageGuess::ofQuery('Tokyo 展示会', ['ja', 'en']), 'a query not wholly in Latin letters');
    }
}

<?php
namespace Test\Discovery;

use App\Lib\Harvester\Discovery\ResultScreen;
use PHPUnit\Framework\TestCase;

final class ResultScreenTest extends TestCase
{
    public function test_a_result_that_names_nothing_of_the_request_is_not_read(): void
    {
        $s = new ResultScreen('Collect peer-reviewed papers on solid-state batteries published in 2025 and 2026, with title, authors, journal, year, DOI and URL');
        $this->assertTrue($s->off(['title' => '2026 - Wikipedia', 'description' => '2026 is the current year, and the 26th year of the 21st century']));
        $this->assertTrue($s->off(['title' => 'Employer Health Benefits Survey 2025', 'description' => 'The annual survey of employer-sponsored health benefits']));
        $this->assertFalse($s->off(['title' => 'Solid-state battery materials and mechanisms', 'description' => '']));
        $this->assertFalse($s->off(['title' => 'Latest research', 'description' => 'New papers in energy storage']), 'one word of the subject is enough');
        $this->assertFalse($s->off(['title' => '', 'description' => '']), 'nothing to judge on: read');
        $this->assertFalse($s->off(['title' => 'Directory', 'description' => 'Book online']), 'too few words to say: read');
    }

    public function test_word_forms_and_close_languages_meet_on_their_stem(): void
    {
        $s = new ResultScreen('Collect dentists in Casablanca, Morocco, including their name, phone number and website');
        $this->assertFalse($s->off(['title' => 'Cabinet dentaire Maarif', 'description' => 'Prenez rendez-vous']));
        $this->assertFalse($s->off(['title' => 'Annuaire des médecins à Casablanca', 'description' => '']));
        $this->assertTrue($s->off(['title' => 'Weather forecast', 'description' => 'Rain expected tomorrow']));
    }

    public function test_a_search_in_several_languages_is_screened_on_the_subject_in_each_and_reads_when_in_doubt(): void
    {
        $terms = [['language' => 'fr', 'subject' => ['dentiste'], 'entity' => ['cabinet dentaire']], ['language' => 'en', 'subject' => ['dentist', 'teeth'], 'entity' => ['dental practice']]];
        $s = new ResultScreen('Collecter les cabinets dentaires de Casablanca avec leur nom et leur téléphone', $terms, ['fr', 'en'], 'fr');
        $this->assertFalse($s->off(['title' => 'Teeth whitening and braces offices', 'description' => 'Reviews of the best offices in town, updated weekly']), 'an English term');
        $this->assertTrue($s->off(['title' => 'Football league standings', 'description' => 'Weekend fixtures and the table for every club']));
        $this->assertFalse($s->off(['title' => 'الدار البيضاء دليل شامل للمدينة', 'description' => 'كل ما تحتاج معرفته عن المدينة وأحيائها ومطاعمها']), 'a script the screen has no word of: read');
        // A language of the search whose terms the drafter did not state: its script's results are read.
        $s = new ResultScreen('Collecter les cabinets dentaires de Casablanca', [['language' => 'fr', 'subject' => ['dentiste']]], ['fr', 'ar'], 'fr');
        $this->assertFalse($s->off(['title' => 'دليل المدينة الشامل', 'description' => 'كل ما تحتاج معرفته عن المدينة وأحيائها']));
        $this->assertTrue($s->off(['title' => 'Prévisions météo pour la semaine', 'description' => 'Températures et pluie attendues ville par ville']), 'French is stated: screened');
    }

    public function test_words_of_scripts_with_prefixes_or_no_spaces_meet_when_one_holds_the_other(): void
    {
        $s = new ResultScreen('اجمع عيادات طب الأسنان', [['language' => 'ar', 'subject' => ['أسنان']]], ['ar'], 'ar');
        $this->assertFalse($s->off(['title' => 'دليل أطباء أسنان معتمدين قريبين منك', 'description' => 'عناوين وأرقام هواتف']));
        $this->assertTrue($s->off(['title' => 'حالة الطقس في المدينة هذا الأسبوع', 'description' => 'درجات الحرارة والرياح والأمطار المتوقعة']));
        $s = new ResultScreen('東京の歯科医院を集める', [['language' => 'ja', 'subject' => ['歯科', '歯医者']]], ['ja'], 'ja');
        $this->assertFalse($s->off(['title' => '渋谷で評判の歯医者さんランキング', 'description' => '口コミと予約、診療時間、最寄り駅の情報']));
        \App\Lib\Harvester\Language\TextUnits::useIcu(false);
        try {
            $this->assertFalse($s->off(['title' => '山手線の時刻表と乗り換え案内', 'description' => '始発と終電、各駅のホーム番号']), 'no word breaker: read');
        } finally {
            \App\Lib\Harvester\Language\TextUnits::useIcu(null);
        }
    }

    public function test_a_search_wholly_in_english_is_screened_as_before_on_the_requests_own_words(): void
    {
        $s = new ResultScreen('Collect dentists in Casablanca with phone', [['language' => 'en', 'subject' => ['orthodontist']]], ['en'], 'en');
        $this->assertTrue($s->off(['title' => 'Top orthodontist offices', 'description' => 'Reviews and opening hours of offices']), 'its terms are not used');
    }
}


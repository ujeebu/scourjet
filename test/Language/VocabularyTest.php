<?php
namespace Test\Language;

use App\Lib\Harvester\Entity\{IdentityTokens, ItemQualifiers};
use App\Lib\Harvester\Language\Vocabulary;
use App\Lib\Harvester\Read\ListCompleteness;
use PHPUnit\Framework\TestCase;

/**
 * The engine's vocabulary is language-keyed data read through one loader (M4): each file in the
 * shape of reveal_deny.json holds English, French, Spanish, German, Arabic and Japanese at least;
 * month names come from ICU's data; and English reads exactly what it read before.
 */
final class VocabularyTest extends TestCase
{
    /** file => its categories */
    private const FILES = [
        'dates' => ['published', 'updated', 'page_other', 'range_to'],
        'count_words' => ['count'],
        'list_truncation' => ['markers'],
        'offer_conditions' => ['conditions', 'grades', 'locks'],
        'honorifics' => ['titles'],
        'reference_headings' => ['headings'],
    ];

    protected function tearDown(): void
    {
        Vocabulary::reset();
    }

    public function test_every_vocabulary_file_is_keyed_by_language_and_holds_the_six_languages(): void
    {
        foreach (self::FILES as $file => $categories) {
            $j = json_decode((string) file_get_contents(dirname(__DIR__, 2) . "/app/Config/$file.json"), true);
            $this->assertSame(2, $j['version'] ?? null, $file);
            $this->assertNotSame('', trim((string) ($j['about'] ?? '')), "$file says what it is");
            $this->assertSame($categories, Vocabulary::categories($file), $file);
            foreach ($categories as $c) {
                foreach (Vocabulary::LANGUAGES as $lang) {
                    $this->assertNotSame([], Vocabulary::words($file, $c, [$lang]), "$file $c: $lang");
                }
            }
        }
    }

    public function test_english_reads_what_it_read_before(): void
    {
        // The flat lists the files held before they were keyed by language.
        $conditions = ['renewed', 'renewed premium', 'refurbished', 'reconditioned', 'remanufactured', 'recertified', 'pre owned', 'preowned', 'used', 'second hand', 'open box',
            'grade a', 'grade b', 'grade c', 'prepaid', 'pre paid', 'carrier locked', 'locked to', 'sim locked', 'network locked', 'reconditionne', 'reconditionnee', 'occasion',
            'seconde main', 'prepaye', 'bloque', 'reacondicionado', 'reacondicionada', 'usado', 'usada', 'prepago', 'bloqueado', 'generalüberholt', 'generaluberholt', 'gebraucht',
            'aufbereitet', 'prepaid karte', 'simlock', 'ricondizionato', 'ricondizionata', 'usato', 'usata', 'ricaricabile', 'recondicionado', 'recondicionada', 'seminovo', 'pre pago'];
        $this->assertSame($conditions, array_slice(Vocabulary::words('offer_conditions', 'conditions'), 0, count($conditions)), 'the same words, in the same order, before the new languages');
        $this->assertSame(['count', 'counts', 'number', 'num', 'nb', 'total', 'qty', 'quantity', 'of'], Vocabulary::words('count_words', 'count', ['en']));
        $markers = ['\bet\s+al\b', '…', '\.\.\.', '\+\s*\d+\s*(more|others)?\b', '\band\s+\d+\s+(more|others)\b'];
        $this->assertEqualsCanonicalizing($markers, Vocabulary::words('list_truncation', 'markers', ['en']));
        $titles = ['dr', 'dr.', 'pr', 'pr.', 'prof', 'prof.', 'mr', 'mr.', 'mrs', 'mrs.', 'ms', 'ms.', 'mme', 'mme.', 'mlle', 'mlle.', 'sir', 'dame',
            'الدكتور', 'الدكتورة', 'الدكتوره', 'دكتور', 'الاستاذ', 'الاستاذة'];
        $this->assertSame([], array_values(array_diff($titles, IdentityTokens::honorifics())), 'every title of before is still one');
        $this->assertSame(['published', 'posted'], Vocabulary::words('dates', 'published', ['en']));
        $this->assertSame(['updated', 'modified'], Vocabulary::words('dates', 'updated', ['en']));
        $this->assertSame(['listed', 'retrieved', 'accessed', 'as of', 'today'], Vocabulary::words('dates', 'page_other', ['en']));
        // English behaviour, through the code that reads them.
        $this->assertSame(['benali', 'karim'], IdentityTokens::of('Dr. Karim Benali'));
        $this->assertTrue(ListCompleteness::marked('Smith J, Lee K, et al.'));
        $this->assertFalse(ListCompleteness::marked('Smith J, Lee K'));
        $this->assertSame('refurbished', ItemQualifiers::condition('Apple iPhone 17 Pro 256GB (Refurbished)', 'iPhone 17 Pro 256GB prices'));
    }

    public function test_the_other_languages_are_read_too(): void
    {
        $this->assertTrue(ListCompleteness::marked('Dupont M., Martin L. et 4 autres'));
        $this->assertTrue(ListCompleteness::marked('Müller A, Schmidt B u. a.'));
        $this->assertTrue(ListCompleteness::marked('أحمد، محمد وآخرون'));
        $this->assertTrue(ListCompleteness::marked('田中、佐藤ほか3名'));
        $this->assertSame(['anna', 'muller'], IdentityTokens::of('Frau Müller Anna'));
        $this->assertSame(['garcia', 'lopez'], IdentityTokens::of('Dra. García López'));
        $this->assertSame('中古', ItemQualifiers::condition('iPhone 17 Pro 256GB 中古 美品', 'iPhone 17 Pro 256GB'));
        $this->assertSame('مستعمل', ItemQualifiers::condition('ايفون 17 برو مستعمل', 'iPhone 17 Pro'));
    }

    public function test_month_names_come_from_icu_in_each_language(): void
    {
        if (!class_exists(\IntlDateFormatter::class)) { $this->markTestSkipped('intl'); }
        $this->assertSame(1, Vocabulary::months('fr')['janvier']);
        $this->assertSame(1, Vocabulary::months('fr')['janv']);
        $this->assertSame(2, Vocabulary::months('fr')['fevrier'], 'accents folded');
        $this->assertSame(8, Vocabulary::months('fr')['aout']);
        $this->assertSame(3, Vocabulary::months('de')['marz']);
        $this->assertSame(10, Vocabulary::months('de')['okt']);
        $this->assertSame(9, Vocabulary::months('es')['septiembre']);
        $this->assertSame(1, Vocabulary::months('ar')['يناير']);
        $this->assertSame(5, Vocabulary::months('en')['may']);
        $this->assertSame(3, Vocabulary::months('ja')['3月'], 'Japanese writes a month with its number');
    }
}

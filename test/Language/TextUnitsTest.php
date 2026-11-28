<?php
namespace App\Test\Language;

use App\Lib\Harvester\Entity\IdentityTokens;
use App\Lib\Harvester\Language\TextUnits;
use PHPUnit\Framework\TestCase;

final class TextUnitsTest extends TestCase
{
    protected function tearDown(): void
    {
        TextUnits::useIcu(null);
    }

    public function test_text_with_no_run_of_a_no_space_script_folds_and_splits_as_before(): void
    {
        $before = static function (string $text): string {   // the fold every name was compared by before
            $s = (string) \Normalizer::normalize(mb_strtolower($text, 'UTF-8'), \Normalizer::FORM_D);
            return trim((string) preg_replace('/[^\p{L}\p{N}]+/u', ' ', (string) preg_replace('/\p{Mn}+/u', '', $s)));
        };
        foreach (['Dr. Leila Chraïbi', 'Café de la Gare — 3ème', 'الدكتور أحمد بنعلي', 'Стоматология «Улыбка»', 'O\'Neil & Sons, Inc.', 'Zahnärzte München'] as $t) {
            $this->assertSame($before($t), TextUnits::fold($t), $t);
            $this->assertSame(explode(' ', $before($t)), TextUnits::words($t), $t);
        }
    }

    public function test_voicing_marks_and_hangul_are_kept_as_written(): void
    {
        $this->assertSame('がっこう', TextUnits::fold('がっこう'));
        $this->assertNotSame(TextUnits::fold('かっこう'), TextUnits::fold('がっこう'), 'が is not か');
        $this->assertSame('서울치과', TextUnits::fold('서울치과'));
    }

    /** @return array<string, array{0: bool}> */
    public static function breakers(): array
    {
        return ['ICU word breaker' => [true], 'script-change fallback' => [false]];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('breakers')]
    public function test_a_run_with_no_spaces_is_cut_into_words(bool $icu): void
    {
        TextUnits::useIcu($icu);
        $this->assertSame(['株式会社', 'abc', '渋谷'], TextUnits::words('株式会社ABC 渋谷'));
        $this->assertSame(['abc', '渋谷'], TextUnits::words('ABC渋谷'));
        $words = TextUnits::words('渋谷区の田中歯科医院です');
        $this->assertSame('渋谷区の田中歯科医院です', implode('', $words), 'no character is lost or added');
        $this->assertGreaterThan(1, count($words));
    }

    public function test_evidence_length_is_two_characters_in_a_script_with_no_spaces(): void
    {
        $this->assertTrue(TextUnits::isEvidence('田中'));
        $this->assertFalse(TextUnits::isEvidence('区'));
        $this->assertFalse(TextUnits::isEvidence('dr'));
        $this->assertTrue(TextUnits::isEvidence('abc'));
        $this->assertSame(['田中', '歯科'], IdentityTokens::significant(['田中', '歯科', 'の']));
        $this->assertSame([], IdentityTokens::initials(['の', '区']), 'a one-character word of such a script is no initial');
    }

    public function test_column_keys_keep_every_script_and_never_collide_on_empty(): void
    {
        $this->assertSame('phone_number', TextUnits::columnKey('Phone number'));
        $this->assertSame('phone_number', TextUnits::columnKey('phone_number'));
        $this->assertSame('telephone', TextUnits::columnKey('Téléphone'));
        $this->assertNotSame(TextUnits::columnKey('الهاتف'), TextUnits::columnKey('العنوان'));
        $this->assertNotSame(TextUnits::columnKey('電話番号'), TextUnits::columnKey('住所'));
        $this->assertNotSame('', TextUnits::columnKey('!!'));
        $this->assertNotSame(TextUnits::columnKey('!!'), TextUnits::columnKey('??'));
    }

    public function test_script_is_the_one_most_letters_are_in(): void
    {
        $this->assertSame('Arabic', TextUnits::script('عيادة Dr'));
        $this->assertSame('Latin', TextUnits::script('Café 2026'));
        $this->assertSame('', TextUnits::script('2026'));
    }
}

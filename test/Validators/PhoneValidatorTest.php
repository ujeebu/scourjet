<?php
namespace App\Test\Validators;

use App\Lib\Harvester\Validators\PhoneValidator;
use PHPUnit\Framework\TestCase;

/**
 * The one phone path (libphonenumber): a number written with its country code is kept as that
 * number when it is a valid number of that code; a national number takes the search's country only
 * when it is valid there and no page signal says otherwise, and is kept as written when it is valid
 * in a country the page names. A number that is no valid number (too short for its code, a
 * fragment of a registration number) is refused, never repaired; a number is never given a
 * country it was not written with.
 */
class PhoneValidatorTest extends TestCase
{
    /** @dataProvider cases */
    public function test_numbers_keep_what_the_page_wrote(?string $region, array $elsewhere, string $in, ?string $out): void
    {
        $r = (new PhoneValidator($region, $elsewhere))->validate($in);
        if ($out === null) {
            $this->assertFalse($r->valid, "rejected: $in");
            return;
        }
        $this->assertTrue($r->valid, "kept: $in");
        $this->assertSame($out, $r->normalized, $in);
    }

    public static function cases(): array
    {
        return [
            'international'                   => [null, [], '+44 20 7946 0958', '+442079460958'],
            '00 prefix'                       => [null, [], '0044 20 7946 0958', '+442079460958'],
            'another country in a search'     => ['MA', [], '+33 5 45 69 45 55', '+33545694555'],
            'a trunk 0 after the code'        => ['MA', [], '+2120620727300', '+212620727300'],
            'national, valid in the search'   => ['MA', [], '0522 36 08 90', '+212522360890'],
            'mobile, valid in the search'     => ['MA', [], '06 20 72 73 00', '+212620727300'],
            'national, not valid there'       => ['MA', [], '05 45 69 45 55', null],
            'another trunk format'            => ['MA', [], '04 78 94 58 29', null],
            'valid where the page says'       => ['MA', ['FR'], '05 45 69 45 55', '05 45 69 45 55'],
            'the page says another country'   => ['MA', ['FR'], '0522 36 08 90', '0522 36 08 90'],
            'no search country'               => [null, [], '(512) 555-0142', '(512) 555-0142'],
            'a us search'                     => ['US', [], '(512) 555-0142', '+15125550142'],
            'an invalid international number' => ['MA', [], '+1 522 227 050', null],
            'too short for its country code'  => [null, [], '+3130318', null],
            'too short, in a search'          => ['FR', [], '+3130318', null],
            'a registration number fragment'  => ['FR', [], '273 455 0003', null],
            'a valid local number'            => ['FR', [], '01 87 20 00 19', '+33187200019'],
            'a french mobile'                 => ['FR', [], '06 52 35 55 56', '+33652355556'],
            'a french international number'   => ['FR', [], '+33 4 91 35 70 00', '+33491357000'],
            'a moroccan international number' => ['MA', [], '+212 5 22-33 44 55', '+212522334455'],
            'a moroccan mobile, spaced'       => ['MA', [], '+212 6 61 22 33 44', '+212661223344'],
            'a label after the number'        => ['MA', [], '0522 23 49 05 (standard)', '+212522234905'],
            'an extension in words'           => ['MA', [], '+212 5 22 23 49 05 poste 12', '+212522234905'],
            'a label before the number'       => ['FR', [], 'Tel : 01 87 20 00 19', '+33187200019'],
            'guadeloupe, landline, in france' => ['FR', [], '0590 82 59 23', '0590 82 59 23'],
            'guadeloupe, mobile, in france'   => ['FR', [], '0690 82 59 23', '0690 82 59 23'],
            'reunion, landline, in france'    => ['FR', [], '0262 21 00 00', '0262 21 00 00'],
            'reunion, mobile, in france'      => ['FR', [], '0692 12 34 56', '0692 12 34 56'],
            'guyane, in france'               => ['FR', [], '0594 30 00 00', '0594 30 00 00'],
            'martinique: never +33'           => ['FR', [], '0596 60 00 00', '0596 60 00 00'],
            'mayotte: never +33'              => ['FR', [], '0269 61 00 00', '0269 61 00 00'],
            'a french premium number'         => ['FR', [], '08 92 68 08 92', '+33892680892'],
            'a french freephone number'       => ['FR', [], '0 800 12 34 56', '+33800123456'],
            'paris, in a reunion search'      => ['RE', [], '01 53 05 56 11', '01 53 05 56 11'],
            'martinique, in a guadeloupe one' => ['GP', [], '0596 60 00 00', '0596 60 00 00'],
            'reunion, in a martinique one'    => ['MQ', [], '0262 21 00 00', '0262 21 00 00'],
            'a french mobile, in reunion'     => ['RE', [], '06 12 34 56 78', '06 12 34 56 78'],
            'reunion, in a reunion search'    => ['RE', [], '0262 21 00 00', '+262262210000'],
            'arabic-indic digits'             => ['MA', [], '٠٥٢٢٣٦٠٨٩٠', '+212522360890'],
            'persian digits'                  => ['MA', [], '۰۵۲۲۳۶۰۸۹۰', '+212522360890'],
            'several numbers: the first'      => ['MA', [], '05 22 23 49 05 / 06 61 23 45 67', '+212522234905'],
            'empty'                           => ['MA', [], '', null],
            'words'                           => ['MA', [], 'call us', null],
            'too short'                       => ['MA', [], '12345', null],
        ];
    }

    public function test_a_number_that_is_no_valid_number_says_why(): void
    {
        $this->assertSame(PhoneValidator::INVALID, (new PhoneValidator('FR'))->validate('+3130318')->reason, 'parses, but no number of its code is this short');
        $this->assertSame(PhoneValidator::INVALID, (new PhoneValidator('FR'))->validate('273 455 0003')->reason, 'no number of the search country');
        $this->assertSame(PhoneValidator::NOT_A_PHONE, (new PhoneValidator('FR'))->validate('12345')->reason);
    }

    public function test_a_search_of_several_countries_reads_a_national_number_in_each(): void
    {
        $v = new PhoneValidator(null, [], ['MA', 'FR']);
        $this->assertSame('05 45 69 45 55', $v->validate('05 45 69 45 55')->normalized, 'valid in one of them: kept as written');
        $this->assertFalse($v->validate('273 455 0003')->valid, 'valid in none of them');
    }
}

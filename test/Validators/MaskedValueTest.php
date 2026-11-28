<?php
namespace Test\Validators;

use App\Lib\Harvester\Validators\MaskedValue;
use PHPUnit\Framework\TestCase;

/**
 * A value a page shows in place of the real one is never a value (app/Config/masked_values.json). The masked forms are the
 * ones a lead site's public pages showed (the comparison study's dentists in Casablanca, d7leadfinder.com: "CABINET
 * DENTAIRE RA...", "2125200xxxx0", a hashed site address); the guards are real values that look alike.
 */
final class MaskedValueTest extends TestCase
{
    /** @return array<string, array{0: string, 1: string, 2: bool, 3: string}> value, type, identity, why */
    public static function masked(): array
    {
        return [
            'x run in a phone' => ['2125200xxxx0', 'phone', false, MaskedValue::MASK_RUN],
            'x run spaced in a phone' => ['+212 5 22 xx xx xx', 'phone', false, MaskedValue::MASK_RUN],
            'x touching digits in text' => ['Call 06xx xx xx 12', 'string', false, MaskedValue::MASK_RUN],
            'stars in a name' => ['J***n Smith', 'string', true, MaskedValue::MASK_RUN],
            'stars in an email' => ['j***@gmail.com', 'email', false, MaskedValue::MASK_RUN],
            'dots in a phone' => ['+33 6 •• •• •• ••', 'phone', false, MaskedValue::MASK_RUN],
            'a word cut by "..."' => ['CABINET DENTAIRE RA...', 'string', true, MaskedValue::CUT_WORD],
            'a word cut by "…"' => ['Centre Dentaire Kha…', 'string', false, MaskedValue::CUT_WORD],
            'an identity cut after a space' => ['CENTRE DENTAIRE DR ...', 'string', true, MaskedValue::CUT_WORD],
            'an Arabic name cut' => ['مركز طب الأس...', 'string', true, MaskedValue::CUT_WORD],
            'hidden alone' => ['Hidden', 'phone', false, MaskedValue::HIDDEN],
            'hidden in brackets' => ['[masqué]', 'email', false, MaskedValue::HIDDEN],
            'login to view' => ['Login to view phone', 'phone', false, MaskedValue::HIDDEN],
            'French login phrase' => ['Connectez-vous pour voir le numéro', 'phone', false, MaskedValue::HIDDEN],
            'Spanish unlock' => ['Desbloquear contacto', 'email', false, MaskedValue::HIDDEN],
            'German members only' => ['Nur für Mitglieder', 'string', false, MaskedValue::HIDDEN],
            'Arabic login phrase' => ['سجل الدخول لعرض الرقم', 'phone', false, MaskedValue::HIDDEN],
            'Japanese members only' => ['会員限定', 'string', false, MaskedValue::HIDDEN],
            'a hashed site address' => ['https://lamiabd4e3e95cc68l.com', 'url', false, MaskedValue::HASHED_HOST],
            'a short hash under a subdomain' => ['https://cd.tahde5788acl.com', 'url', false, MaskedValue::HASHED_HOST],
            'a digit-heavy hash' => ['https://dr.jal869751f31427l.com', 'url', false, MaskedValue::HASHED_HOST],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('masked')]
    public function test_a_masked_value_is_told(string $value, string $type, bool $identity, string $why): void
    {
        $this->assertSame($why, MaskedValue::why($value, $type, $identity));
    }

    /** @return array<string, array{0: string, 1: string, 2: bool}> */
    public static function values(): array
    {
        return [
            'a lone X initial' => ['Dr. X. Martin', 'string', true],
            'a size' => ['Model XXL', 'string', true],
            'roman numerals' => ['XXe siècle', 'string', false],
            'xx inside a word' => ['Exxon Mobil', 'string', true],
            'xx inside another word' => ['Maxxis Tires', 'string', true],
            'an ellipsis inside a description' => ['Section ...and more', 'string', false],
            'a list that ends naturally' => ['Cleaning, whitening and more...', 'string', false],
            'a long sentence ending so' => ['A long description that ends with an ellipsis like this one, and it is really quite long indeed...', 'string', false],
            'prose in a text column' => ['Our team speaks French and Arab…', 'text', false],
            'a name with hidden in it' => ['Hidden Valley Dental', 'string', true],
            'a full phone' => ['+212520806806', 'phone', false],
            'a phone extension' => ['555-1234 x12', 'phone', false],
            'a suite number' => ['Suite #12', 'string', false],
            'a real site' => ['https://centredentairekhalil.ma', 'url', false],
            'a site with a year' => ['https://decade2020.com', 'url', false],
            'a link with a token in its path' => ['https://cna.st/p/5RXFQ35D2cGEWMfZqJdBnCYmioSuhzvoFdc82jLQK87f4rHRNe7Y6', 'url', false],
            'a full name' => ['Digital Dental Clinic', 'string', true],
            'a generated host between hyphens' => ['https://entry-3fa9c1b27d-1.example/', 'url', false],
            'a hash as a whole label' => ['https://d1a2b3c4d5e6f7.cloudfront.net/x', 'url', false],
            'a short list kept as is' => ['Implants, crowns, etc...', 'string', false],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('values')]
    public function test_a_value_that_only_looks_alike_is_kept(string $value, string $type, bool $identity): void
    {
        $this->assertNull(MaskedValue::why($value, $type, $identity));
    }
}

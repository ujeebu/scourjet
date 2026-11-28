<?php
namespace App\Lib\Harvester\Reveal;

/**
 * The words a page reveal goes by, kept as data in app/Config:
 *
 * - reveal_phrases.json: the labels of the controls a reveal may click, by kind (contact, expand,
 *   load_more), the data-* attribute words of contact controls, the surcharge text that marks a
 *   revealed number as a possible premium relay, and the barrier text (CAPTCHA, login, paywall)
 *   that stops a reveal;
 * - reveal_deny.json: the labels a reveal never clicks, by category (subscribe, login, signup,
 *   consent, buy, confirm, delete, social, unlock, call, priced) and language, and the generic
 *   words a recipe's text pattern may not be on its own, and the id and class parts that name a
 *   cookie-consent banner (no control inside one is clicked).
 *
 * Every label is matched folded (fold()): lower case, accents and punctuation dropped, as whole
 * words. The reveal script folds the same way (app/Config/reveal/reveal.js), and gets these
 * lists as data (scriptConfig()).
 */
final class RevealVocabulary
{
    public const KINDS = ['contact', 'expand', 'load_more'];

    /**
     * Letters NFD splits into a base and combining marks => that base (Latin, Latin Extended,
     * Arabic), for a PHP without intl: fold() then gives what it gives with intl.
     */
    private const DECOMPOSED = [
        'À' => 'A', 'Á' => 'A', 'Â' => 'A', 'Ã' => 'A', 'Ä' => 'A', 'Å' => 'A', 'Ç' => 'C', 'È' => 'E', 'É' => 'E',
        'Ê' => 'E', 'Ë' => 'E', 'Ì' => 'I', 'Í' => 'I', 'Î' => 'I', 'Ï' => 'I', 'Ñ' => 'N', 'Ò' => 'O', 'Ó' => 'O',
        'Ô' => 'O', 'Õ' => 'O', 'Ö' => 'O', 'Ù' => 'U', 'Ú' => 'U', 'Û' => 'U', 'Ü' => 'U', 'Ý' => 'Y', 'à' => 'a',
        'á' => 'a', 'â' => 'a', 'ã' => 'a', 'ä' => 'a', 'å' => 'a', 'ç' => 'c', 'è' => 'e', 'é' => 'e', 'ê' => 'e',
        'ë' => 'e', 'ì' => 'i', 'í' => 'i', 'î' => 'i', 'ï' => 'i', 'ñ' => 'n', 'ò' => 'o', 'ó' => 'o', 'ô' => 'o',
        'õ' => 'o', 'ö' => 'o', 'ù' => 'u', 'ú' => 'u', 'û' => 'u', 'ü' => 'u', 'ý' => 'y', 'ÿ' => 'y', 'Ā' => 'A',
        'ā' => 'a', 'Ă' => 'A', 'ă' => 'a', 'Ą' => 'A', 'ą' => 'a', 'Ć' => 'C', 'ć' => 'c', 'Ĉ' => 'C', 'ĉ' => 'c',
        'Ċ' => 'C', 'ċ' => 'c', 'Č' => 'C', 'č' => 'c', 'Ď' => 'D', 'ď' => 'd', 'Ē' => 'E', 'ē' => 'e', 'Ĕ' => 'E',
        'ĕ' => 'e', 'Ė' => 'E', 'ė' => 'e', 'Ę' => 'E', 'ę' => 'e', 'Ě' => 'E', 'ě' => 'e', 'Ĝ' => 'G', 'ĝ' => 'g',
        'Ğ' => 'G', 'ğ' => 'g', 'Ġ' => 'G', 'ġ' => 'g', 'Ģ' => 'G', 'ģ' => 'g', 'Ĥ' => 'H', 'ĥ' => 'h', 'Ĩ' => 'I',
        'ĩ' => 'i', 'Ī' => 'I', 'ī' => 'i', 'Ĭ' => 'I', 'ĭ' => 'i', 'Į' => 'I', 'į' => 'i', 'İ' => 'I', 'Ĵ' => 'J',
        'ĵ' => 'j', 'Ķ' => 'K', 'ķ' => 'k', 'Ĺ' => 'L', 'ĺ' => 'l', 'Ļ' => 'L', 'ļ' => 'l', 'Ľ' => 'L', 'ľ' => 'l',
        'Ń' => 'N', 'ń' => 'n', 'Ņ' => 'N', 'ņ' => 'n', 'Ň' => 'N', 'ň' => 'n', 'Ō' => 'O', 'ō' => 'o', 'Ŏ' => 'O',
        'ŏ' => 'o', 'Ő' => 'O', 'ő' => 'o', 'Ŕ' => 'R', 'ŕ' => 'r', 'Ŗ' => 'R', 'ŗ' => 'r', 'Ř' => 'R', 'ř' => 'r',
        'Ś' => 'S', 'ś' => 's', 'Ŝ' => 'S', 'ŝ' => 's', 'Ş' => 'S', 'ş' => 's', 'Š' => 'S', 'š' => 's', 'Ţ' => 'T',
        'ţ' => 't', 'Ť' => 'T', 'ť' => 't', 'Ũ' => 'U', 'ũ' => 'u', 'Ū' => 'U', 'ū' => 'u', 'Ŭ' => 'U', 'ŭ' => 'u',
        'Ů' => 'U', 'ů' => 'u', 'Ű' => 'U', 'ű' => 'u', 'Ų' => 'U', 'ų' => 'u', 'Ŵ' => 'W', 'ŵ' => 'w', 'Ŷ' => 'Y',
        'ŷ' => 'y', 'Ÿ' => 'Y', 'Ź' => 'Z', 'ź' => 'z', 'Ż' => 'Z', 'ż' => 'z', 'Ž' => 'Z', 'ž' => 'z', 'Ơ' => 'O',
        'ơ' => 'o', 'Ư' => 'U', 'ư' => 'u', 'Ǎ' => 'A', 'ǎ' => 'a', 'Ǐ' => 'I', 'ǐ' => 'i', 'Ǒ' => 'O', 'ǒ' => 'o',
        'Ǔ' => 'U', 'ǔ' => 'u', 'Ǖ' => 'U', 'ǖ' => 'u', 'Ǘ' => 'U', 'ǘ' => 'u', 'Ǚ' => 'U', 'ǚ' => 'u', 'Ǜ' => 'U',
        'ǜ' => 'u', 'Ǟ' => 'A', 'ǟ' => 'a', 'Ǡ' => 'A', 'ǡ' => 'a', 'Ǣ' => 'Æ', 'ǣ' => 'æ', 'Ǧ' => 'G', 'ǧ' => 'g',
        'Ǩ' => 'K', 'ǩ' => 'k', 'Ǫ' => 'O', 'ǫ' => 'o', 'Ǭ' => 'O', 'ǭ' => 'o', 'Ǯ' => 'Ʒ', 'ǯ' => 'ʒ', 'ǰ' => 'j',
        'Ǵ' => 'G', 'ǵ' => 'g', 'Ǹ' => 'N', 'ǹ' => 'n', 'Ǻ' => 'A', 'ǻ' => 'a', 'Ǽ' => 'Æ', 'ǽ' => 'æ', 'Ǿ' => 'Ø',
        'ǿ' => 'ø', 'Ȁ' => 'A', 'ȁ' => 'a', 'Ȃ' => 'A', 'ȃ' => 'a', 'Ȅ' => 'E', 'ȅ' => 'e', 'Ȇ' => 'E', 'ȇ' => 'e',
        'Ȉ' => 'I', 'ȉ' => 'i', 'Ȋ' => 'I', 'ȋ' => 'i', 'Ȍ' => 'O', 'ȍ' => 'o', 'Ȏ' => 'O', 'ȏ' => 'o', 'Ȑ' => 'R',
        'ȑ' => 'r', 'Ȓ' => 'R', 'ȓ' => 'r', 'Ȕ' => 'U', 'ȕ' => 'u', 'Ȗ' => 'U', 'ȗ' => 'u', 'Ș' => 'S', 'ș' => 's',
        'Ț' => 'T', 'ț' => 't', 'Ȟ' => 'H', 'ȟ' => 'h', 'Ȧ' => 'A', 'ȧ' => 'a', 'Ȩ' => 'E', 'ȩ' => 'e', 'Ȫ' => 'O',
        'ȫ' => 'o', 'Ȭ' => 'O', 'ȭ' => 'o', 'Ȯ' => 'O', 'ȯ' => 'o', 'Ȱ' => 'O', 'ȱ' => 'o', 'Ȳ' => 'Y', 'ȳ' => 'y',
        'Ḁ' => 'A', 'ḁ' => 'a', 'Ḃ' => 'B', 'ḃ' => 'b', 'Ḅ' => 'B', 'ḅ' => 'b', 'Ḇ' => 'B', 'ḇ' => 'b', 'Ḉ' => 'C',
        'ḉ' => 'c', 'Ḋ' => 'D', 'ḋ' => 'd', 'Ḍ' => 'D', 'ḍ' => 'd', 'Ḏ' => 'D', 'ḏ' => 'd', 'Ḑ' => 'D', 'ḑ' => 'd',
        'Ḓ' => 'D', 'ḓ' => 'd', 'Ḕ' => 'E', 'ḕ' => 'e', 'Ḗ' => 'E', 'ḗ' => 'e', 'Ḙ' => 'E', 'ḙ' => 'e', 'Ḛ' => 'E',
        'ḛ' => 'e', 'Ḝ' => 'E', 'ḝ' => 'e', 'Ḟ' => 'F', 'ḟ' => 'f', 'Ḡ' => 'G', 'ḡ' => 'g', 'Ḣ' => 'H', 'ḣ' => 'h',
        'Ḥ' => 'H', 'ḥ' => 'h', 'Ḧ' => 'H', 'ḧ' => 'h', 'Ḩ' => 'H', 'ḩ' => 'h', 'Ḫ' => 'H', 'ḫ' => 'h', 'Ḭ' => 'I',
        'ḭ' => 'i', 'Ḯ' => 'I', 'ḯ' => 'i', 'Ḱ' => 'K', 'ḱ' => 'k', 'Ḳ' => 'K', 'ḳ' => 'k', 'Ḵ' => 'K', 'ḵ' => 'k',
        'Ḷ' => 'L', 'ḷ' => 'l', 'Ḹ' => 'L', 'ḹ' => 'l', 'Ḻ' => 'L', 'ḻ' => 'l', 'Ḽ' => 'L', 'ḽ' => 'l', 'Ḿ' => 'M',
        'ḿ' => 'm', 'Ṁ' => 'M', 'ṁ' => 'm', 'Ṃ' => 'M', 'ṃ' => 'm', 'Ṅ' => 'N', 'ṅ' => 'n', 'Ṇ' => 'N', 'ṇ' => 'n',
        'Ṉ' => 'N', 'ṉ' => 'n', 'Ṋ' => 'N', 'ṋ' => 'n', 'Ṍ' => 'O', 'ṍ' => 'o', 'Ṏ' => 'O', 'ṏ' => 'o', 'Ṑ' => 'O',
        'ṑ' => 'o', 'Ṓ' => 'O', 'ṓ' => 'o', 'Ṕ' => 'P', 'ṕ' => 'p', 'Ṗ' => 'P', 'ṗ' => 'p', 'Ṙ' => 'R', 'ṙ' => 'r',
        'Ṛ' => 'R', 'ṛ' => 'r', 'Ṝ' => 'R', 'ṝ' => 'r', 'Ṟ' => 'R', 'ṟ' => 'r', 'Ṡ' => 'S', 'ṡ' => 's', 'Ṣ' => 'S',
        'ṣ' => 's', 'Ṥ' => 'S', 'ṥ' => 's', 'Ṧ' => 'S', 'ṧ' => 's', 'Ṩ' => 'S', 'ṩ' => 's', 'Ṫ' => 'T', 'ṫ' => 't',
        'Ṭ' => 'T', 'ṭ' => 't', 'Ṯ' => 'T', 'ṯ' => 't', 'Ṱ' => 'T', 'ṱ' => 't', 'Ṳ' => 'U', 'ṳ' => 'u', 'Ṵ' => 'U',
        'ṵ' => 'u', 'Ṷ' => 'U', 'ṷ' => 'u', 'Ṹ' => 'U', 'ṹ' => 'u', 'Ṻ' => 'U', 'ṻ' => 'u', 'Ṽ' => 'V', 'ṽ' => 'v',
        'Ṿ' => 'V', 'ṿ' => 'v', 'Ẁ' => 'W', 'ẁ' => 'w', 'Ẃ' => 'W', 'ẃ' => 'w', 'Ẅ' => 'W', 'ẅ' => 'w', 'Ẇ' => 'W',
        'ẇ' => 'w', 'Ẉ' => 'W', 'ẉ' => 'w', 'Ẋ' => 'X', 'ẋ' => 'x', 'Ẍ' => 'X', 'ẍ' => 'x', 'Ẏ' => 'Y', 'ẏ' => 'y',
        'Ẑ' => 'Z', 'ẑ' => 'z', 'Ẓ' => 'Z', 'ẓ' => 'z', 'Ẕ' => 'Z', 'ẕ' => 'z', 'ẖ' => 'h', 'ẗ' => 't', 'ẘ' => 'w',
        'ẙ' => 'y', 'ẛ' => 'ſ', 'Ạ' => 'A', 'ạ' => 'a', 'Ả' => 'A', 'ả' => 'a', 'Ấ' => 'A', 'ấ' => 'a', 'Ầ' => 'A',
        'ầ' => 'a', 'Ẩ' => 'A', 'ẩ' => 'a', 'Ẫ' => 'A', 'ẫ' => 'a', 'Ậ' => 'A', 'ậ' => 'a', 'Ắ' => 'A', 'ắ' => 'a',
        'Ằ' => 'A', 'ằ' => 'a', 'Ẳ' => 'A', 'ẳ' => 'a', 'Ẵ' => 'A', 'ẵ' => 'a', 'Ặ' => 'A', 'ặ' => 'a', 'Ẹ' => 'E',
        'ẹ' => 'e', 'Ẻ' => 'E', 'ẻ' => 'e', 'Ẽ' => 'E', 'ẽ' => 'e', 'Ế' => 'E', 'ế' => 'e', 'Ề' => 'E', 'ề' => 'e',
        'Ể' => 'E', 'ể' => 'e', 'Ễ' => 'E', 'ễ' => 'e', 'Ệ' => 'E', 'ệ' => 'e', 'Ỉ' => 'I', 'ỉ' => 'i', 'Ị' => 'I',
        'ị' => 'i', 'Ọ' => 'O', 'ọ' => 'o', 'Ỏ' => 'O', 'ỏ' => 'o', 'Ố' => 'O', 'ố' => 'o', 'Ồ' => 'O', 'ồ' => 'o',
        'Ổ' => 'O', 'ổ' => 'o', 'Ỗ' => 'O', 'ỗ' => 'o', 'Ộ' => 'O', 'ộ' => 'o', 'Ớ' => 'O', 'ớ' => 'o', 'Ờ' => 'O',
        'ờ' => 'o', 'Ở' => 'O', 'ở' => 'o', 'Ỡ' => 'O', 'ỡ' => 'o', 'Ợ' => 'O', 'ợ' => 'o', 'Ụ' => 'U', 'ụ' => 'u',
        'Ủ' => 'U', 'ủ' => 'u', 'Ứ' => 'U', 'ứ' => 'u', 'Ừ' => 'U', 'ừ' => 'u', 'Ử' => 'U', 'ử' => 'u', 'Ữ' => 'U',
        'ữ' => 'u', 'Ự' => 'U', 'ự' => 'u', 'Ỳ' => 'Y', 'ỳ' => 'y', 'Ỵ' => 'Y', 'ỵ' => 'y', 'Ỷ' => 'Y', 'ỷ' => 'y',
        'Ỹ' => 'Y', 'ỹ' => 'y', 'آ' => 'ا', 'أ' => 'ا', 'ؤ' => 'و', 'إ' => 'ا', 'ئ' => 'ي', 'ۀ' => 'ە', 'ۂ' => 'ہ',
        'ۓ' => 'ے',
    ];

    /**
     * @param array<string, list<string>> $kinds kind => folded phrases
     * @param list<string> $deny folded
     * @param list<string> $surcharge folded
     * @param list<string> $barriers folded
     * @param list<string> $dataAttributes lower-case words
     */
    public function __construct(
        public readonly array $kinds,
        public readonly array $deny,
        public readonly array $surcharge,
        public readonly array $barriers,
        public readonly array $dataAttributes,
        /** @var list<string> folded words a recipe's text pattern may not be on its own */
        public readonly array $generic = [],
        /** @var list<string> folded deny words checked against data-* names and values too (all but the label-only categories) */
        public readonly array $denyData = [],
        /** @var list<string> folded words of the deny list's consent category: a dialog or fixed box holding one is a consent banner */
        public readonly array $consent = [],
        /** @var list<string> lower-case parts of a consent banner's id or class (deny list consent_containers) */
        public readonly array $consentContainers = [],
        /** @var list<string> folded words of a control that sends something on the site's behalf (deny list request) */
        public readonly array $request = [],
    ) {}

    /** The installed lists (app/Config). */
    public static function installed(): self
    {
        static $v = null;
        return $v ??= self::fromFiles(dirname(__DIR__, 3) . '/Config/reveal_phrases.json', dirname(__DIR__, 3) . '/Config/reveal_deny.json');
    }

    public static function fromFiles(string $phrasesFile, string $denyFile): self
    {
        $p = json_decode((string) @file_get_contents($phrasesFile), true);
        $d = json_decode((string) @file_get_contents($denyFile), true);
        if (!is_array($p) || !is_array($d)) {
            throw new \RuntimeException('reveal phrase lists are missing or not JSON');
        }
        return self::fromArrays($p, $d);
    }

    /** @param array<string,mixed> $phrases reveal_phrases.json @param array<string,mixed> $deny reveal_deny.json */
    public static function fromArrays(array $phrases, array $deny): self
    {
        $kinds = [];
        foreach (self::KINDS as $k) {
            $kinds[$k] = self::folded((array) ($phrases['kinds'][$k] ?? []));
        }
        // The deny list by category and language (every list of every category), and any flat list.
        $denied = (array) ($deny['phrases'] ?? []);
        $data = $denied;
        $labelOnly = array_flip(array_map('strval', (array) ($deny['label_only'] ?? [])));
        foreach ((array) ($deny['categories'] ?? []) as $category => $byLanguage) {
            foreach ((array) $byLanguage as $words) {
                array_push($denied, ...array_values((array) $words));
                if (!isset($labelOnly[(string) $category])) {
                    array_push($data, ...array_values((array) $words));
                }
            }
        }
        return new self($kinds, self::folded($denied), self::folded((array) ($phrases['surcharge'] ?? [])),
            self::folded((array) ($phrases['barriers'] ?? [])),
            array_values(array_filter(array_map(static fn($w): string => strtolower(trim((string) $w)), (array) ($phrases['data_attributes'] ?? [])))),
            self::folded((array) ($deny['generic_patterns'] ?? [])), self::folded($data),
            self::folded(array_merge(...array_values(array_map(static fn($w): array => array_values((array) $w), (array) ($deny['categories']['consent'] ?? []))))),
            array_values(array_filter(array_map(static fn($w): string => strtolower(trim((string) $w)), (array) ($deny['consent_containers'] ?? [])))),
            self::folded(array_merge([], ...array_values(array_map(static fn($w): array => array_values((array) $w), (array) ($deny['request'] ?? []))))));
    }

    /**
     * A label as it is matched: lower case, accents dropped, every run of characters other than
     * letters, digits and currency signs one space, trimmed. reveal.js folds the same way.
     */
    public static function fold(string $text, ?bool $intl = null): string
    {
        $intl ??= class_exists(\Normalizer::class);
        $t = $intl ? \Normalizer::normalize($text, \Normalizer::FORM_D) : false;
        if ($t === false) {
            // Without intl: the letters NFD would split, through a table of their bases.
            $t = strtr($text, self::DECOMPOSED);
        }
        $t = preg_replace('/\p{Mn}+/u', '', $t) ?? $text;
        $t = mb_strtolower($t);
        $t = preg_replace('/[^\p{L}\p{N}€£$]+/u', ' ', $t) ?? $t;
        return trim($t);
    }

    /** True when the folded $phrase occurs in $text as whole words. */
    public static function contains(string $text, string $phrase): bool
    {
        $phrase = self::fold($phrase);
        return $phrase !== '' && str_contains(' ' . self::fold($text) . ' ', ' ' . $phrase . ' ');
    }

    /** The first of $phrases (folded) that $text holds as whole words, or null. @param list<string> $phrases */
    public static function firstIn(string $text, array $phrases): ?string
    {
        $t = ' ' . self::fold($text) . ' ';
        foreach ($phrases as $p) {
            if ($p !== '' && str_contains($t, ' ' . $p . ' ')) {
                return $p;
            }
        }
        return null;
    }

    /** The deny phrase $text holds, or null. */
    public function denied(string $text): ?string
    {
        return self::firstIn($text, $this->deny);
    }

    /** The deny phrase a data-* attribute's name or value holds, or null (label-only categories left out). */
    public function deniedData(string $text): ?string
    {
        return self::firstIn($text, $this->denyData);
    }

    /**
     * The kind a control labelled $text reveals, among $kinds (load_more is checked before expand,
     * whose phrases it extends), or null.
     *
     * @param list<string> $kinds
     */
    public function kindOf(string $text, array $kinds = self::KINDS): ?string
    {
        foreach (['load_more', 'contact', 'expand'] as $k) {
            if (in_array($k, $kinds, true) && self::firstIn($text, $this->kinds[$k] ?? []) !== null) {
                return $k;
            }
        }
        return null;
    }

    /** True when $text carries surcharge wording (a possible premium relay). */
    public function surcharged(string $text): bool
    {
        return self::firstIn($text, $this->surcharge) !== null;
    }

    /** True when $text carries barrier wording (CAPTCHA, login or paywall). */
    public function barrier(string $text): bool
    {
        return self::firstIn($text, $this->barriers) !== null;
    }

    /**
     * The lists as the reveal script takes them (data, never code).
     *
     * @param list<string> $kinds the kinds the script may auto-detect
     * @return array{kinds: array<string, list<string>>, all_kinds: array<string, list<string>>, deny: list<string>, deny_data: list<string>, surcharge: list<string>, barriers: list<string>, data_attributes: list<string>, consent: list<string>, consent_containers: list<string>, request: list<string>}
     */
    public function scriptConfig(array $kinds = self::KINDS): array
    {
        return [
            'kinds' => array_intersect_key($this->kinds, array_flip($kinds)),
            // Every kind's phrases, set aside from a label before its request words are looked for (a reveal phrase is no request).
            'all_kinds' => $this->kinds,
            'deny' => $this->deny,
            'deny_data' => $this->denyData,
            'surcharge' => $this->surcharge,
            'barriers' => $this->barriers,
            'data_attributes' => $this->dataAttributes,
            'consent' => $this->consent,
            'consent_containers' => $this->consentContainers,
            'request' => $this->request,
        ];
    }

    /** @param list<mixed> $phrases @return list<string> folded, longest first (the most specific phrase is named) */
    private static function folded(array $phrases): array
    {
        $out = array_values(array_unique(array_filter(array_map(static fn($p): string => self::fold((string) $p), $phrases))));
        usort($out, static fn(string $a, string $b): int => mb_strlen($b) <=> mb_strlen($a));
        return $out;
    }
}

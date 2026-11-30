<?php
namespace Taphra;

use Doctrine\Inflector\InflectorFactory;
use Doctrine\Inflector\Inflector as DoctrineInflector;

/**
 * Inflector — English word inflection and case conversion.
 *
 * Delegates pluralisation/singularisation to doctrine/inflector; keeps
 * the original API (static + instance) so all callers continue to work.
 *
 * Public API
 * ----------
 *   Inflector::getInstance()              → singleton instance
 *   pluralize(string)   / singularize()   → English inflection
 *   studlyCaps(string)                    → PascalCase  (foo_bar → FooBar)
 *   camelize(string)                      → lowerCamelCase (foo_bar → fooBar)
 *   underscore(string)                    → snake_case  (FooBar → foo_bar)
 *   classify(string)                      → PascalCase singular (users → User)
 *   tableize(string)                      → snake_plural (UserPost → user_posts)
 *   humanize(string)                      → human label (author_id → Author)
 *   slug(string, replacement)             → URL slug with transliteration
 *   ordinal(int)                          → 1st, 2nd, 3rd …
 */
class Inflector extends TaphraObject
{
    /** @var Inflector|null */
    private static $instance = null;

    /** @var DoctrineInflector */
    private $doctrine;

    /** @var array  regex → replacement map for accent transliteration */
    private $transliteration = [
        '/ä|æ|ǽ/' => 'ae', '/ö|œ/' => 'oe', '/ü/' => 'ue',
        '/Ä/'     => 'Ae', '/Ü/'   => 'Ue', '/Ö/'  => 'Oe',
        '/À|Á|Â|Ã|Ä|Å|Ǻ|Ā|Ă|Ą|Ǎ/' => 'A',
        '/à|á|â|ã|å|ǻ|ā|ă|ą|ǎ|ª/' => 'a',
        '/Ç|Ć|Ĉ|Ċ|Č/' => 'C', '/ç|ć|ĉ|ċ|č/' => 'c',
        '/Ð|Ď|Đ/'      => 'D', '/ð|ď|đ/'      => 'd',
        '/È|É|Ê|Ë|Ē|Ĕ|Ė|Ę|Ě/' => 'E',
        '/è|é|ê|ë|ē|ĕ|ė|ę|ě/' => 'e',
        '/Ĝ|Ğ|Ġ|Ģ/' => 'G', '/ĝ|ğ|ġ|ģ/' => 'g',
        '/Ĥ|Ħ/'      => 'H', '/ĥ|ħ/'      => 'h',
        '/Ì|Í|Î|Ï|Ĩ|Ī|Ĭ|Ǐ|Į|İ/' => 'I',
        '/ì|í|î|ï|ĩ|ī|ĭ|ǐ|į|ı/' => 'i',
        '/Ĵ/' => 'J', '/ĵ/' => 'j',
        '/Ķ/' => 'K', '/ķ/' => 'k',
        '/Ĺ|Ļ|Ľ|Ŀ|Ł/' => 'L', '/ĺ|ļ|ľ|ŀ|ł/' => 'l',
        '/Ñ|Ń|Ņ|Ň/'   => 'N', '/ñ|ń|ņ|ň|ŉ/' => 'n',
        '/Ò|Ó|Ô|Õ|Ō|Ŏ|Ǒ|Ő|Ơ|Ø|Ǿ/' => 'O',
        '/ò|ó|ô|õ|ō|ŏ|ǒ|ő|ơ|ø|ǿ|º/' => 'o',
        '/Ŕ|Ŗ|Ř/' => 'R', '/ŕ|ŗ|ř/' => 'r',
        '/Ś|Ŝ|Ş|Š/' => 'S', '/ś|ŝ|ş|š|ſ/' => 's',
        '/Ţ|Ť|Ŧ/'   => 'T', '/ţ|ť|ŧ/'     => 't',
        '/Ù|Ú|Û|Ũ|Ū|Ŭ|Ů|Ű|Ų|Ư|Ǔ|Ǖ|Ǘ|Ǚ|Ǜ/' => 'U',
        '/ù|ú|û|ũ|ū|ŭ|ů|ű|ų|ư|ǔ|ǖ|ǘ|ǚ|ǜ/' => 'u',
        '/Ý|Ÿ|Ŷ/' => 'Y', '/ý|ÿ|ŷ/' => 'y',
        '/Ŵ/' => 'W', '/ŵ/' => 'w',
        '/Ź|Ż|Ž/' => 'Z', '/ź|ż|ž/' => 'z',
        '/Æ|Ǽ/' => 'AE', '/ß/' => 'ss',
        '/Ĳ/' => 'IJ',   '/ĳ/' => 'ij',
        '/Œ/' => 'OE',   '/ƒ/' => 'f',
    ];

    /** Private: use getInstance(). Builds the English doctrine/inflector used for every call. */
    private function __construct()
    {
        $this->doctrine = InflectorFactory::create()->build();
    }

    /** The process-wide instance, created on first use. */
    public static function &getInstance(): self
    {
        if (!self::$instance) {
            self::$instance = new self();
        }
        return self::$instance;
    }

    // ------------------------------------------------------------------ inflection

    /** Return the plural form of an English word: 'post' → 'posts'. */
    public function pluralize(string $word): string
    {
        return $this->doctrine->pluralize($word);
    }

    /** Return the singular form of an English word: 'people' → 'person'. */
    public function singularize(string $word): string
    {
        return $this->doctrine->singularize($word);
    }

    // ------------------------------------------------------------------ case conversion

    /**
     * PascalCase: foo_bar → FooBar
     */
    public function studlyCaps(string $word): string
    {
        return ucfirst($this->doctrine->camelize($word));
    }

    /**
     * lowerCamelCase: foo_bar → fooBar
     */
    public function camelize(string $word): string
    {
        return $this->doctrine->camelize($word);
    }

    /**
     * snake_case: FooBar → foo_bar
     */
    public function underscore(string $camelCasedWord): string
    {
        return strtolower(preg_replace('/(?<=\w)([A-Z])/', '_\1', $camelCasedWord));
    }

    /**
     * PascalCase singular from table name: users → User
     */
    public function classify(string $tableName): string
    {
        return ucfirst($this->doctrine->camelize($this->doctrine->singularize($tableName)));
    }

    /**
     * snake_plural from class name: UserPost → user_posts
     */
    public function tableize(string $className): string
    {
        return $this->doctrine->pluralize($this->underscore($className));
    }

    /**
     * Human-readable label: author_id → Author Id
     */
    public function humanize(string $word): string
    {
        return ucwords(str_replace('_', ' ', $word));
    }

    // ------------------------------------------------------------------ slug / ordinal

    /**
     * URL-safe slug with accent transliteration.
     *
     * @param string $string      Input string
     * @param string $replacement Separator character (default '_')
     */
    public function slug(string $string, string $replacement = '_'): string
    {
        $quotedReplacement = preg_quote($replacement, '/');

        $map = $this->transliteration + [
            '/[^\s\p{Ll}\p{Lm}\p{Lo}\p{Lt}\p{Lu}\p{Nd}]/mu' => ' ',
            '/\s+/'                                             => $replacement,
            sprintf('/^[%s]+|[%s]+$/', $quotedReplacement, $quotedReplacement) => '',
        ];

        return preg_replace(array_keys($map), array_values($map), $string);
    }

    /**
     * Ordinal suffix: 1 → '1st', 2 → '2nd', 11 → '11th'
     */
    public function ordinal(int $number): string
    {
        $ends = ['th', 'st', 'nd', 'rd', 'th', 'th', 'th', 'th', 'th', 'th'];
        $mod100 = $number % 100;
        if ($mod100 >= 11 && $mod100 <= 13) {
            return $number . 'th';
        }
        return $number . $ends[$number % 10];
    }

    // ------------------------------------------------------------------ static façade

    /**
     * Static shorthand — delegates to singleton instance.
     *
     * @param string $method
     * @param array  $args
     */
    public static function __callStatic(string $method, array $args)
    {
        return self::getInstance()->$method(...$args);
    }
}

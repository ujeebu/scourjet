<?php
namespace Taphra;

/*

Taphra (https://github.com/taphra/taphra)

*/

/**
 * String utility helpers.
 *
 * All methods are static — no instantiation needed.
 *
 *   TaphraString::slug('Hello World!')     // 'hello-world'
 *   TaphraString::truncate($text, 80)      // word-boundary truncation
 *   TaphraString::excerpt($html, 160)      // strip HTML then truncate
 *   TaphraString::camel('foo_bar_baz')     // 'fooBarBaz'
 *   TaphraString::snake('FooBarBaz')       // 'foo_bar_baz'
 *   TaphraString::startsWith($str, 'pre')
 *   TaphraString::endsWith($str, 'suf')
 *   TaphraString::contains($str, 'needle')
 *   TaphraString::ellipsis($str, 100)      // hard-cut with '...'
 *   TaphraString::normalize($str)          // collapse whitespace
 *   TaphraString::simpleHtmlToText($html)
 *   TaphraString::studlyCaps('foo-bar')    // 'FooBar'
 */
class TaphraString extends TaphraObject {

  // ── Predicates ─────────────────────────────────────────────────────────────

  /**
   * Returns true when $haystack begins with $needle.
   *
   * @param string $haystack
   * @param string $needle
   * @return bool
   */
  public static function startsWith(string $haystack, string $needle): bool {
    return !strncmp($haystack, $needle, strlen($needle));
  }

  /**
   * Returns true when $haystack ends with $needle.
   *
   * @param string $haystack
   * @param string $needle
   * @return bool
   */
  public static function endsWith(string $haystack, string $needle): bool {
    return $needle !== '' && substr($haystack, -strlen($needle)) === $needle;
  }

  /**
   * Returns true when $haystack contains $needle.
   *
   * @param string $haystack
   * @param string $needle
   * @return bool
   */
  public static function contains(string $haystack, string $needle): bool {
    return $needle !== '' && strpos($haystack, $needle) !== false;
  }

  // ── Truncation ─────────────────────────────────────────────────────────────

  /**
   * Hard-cut truncation with a suffix (legacy helper).
   *
   * @param string $str
   * @param int    $len  Total length including suffix
   * @return string
   */
  public static function ellipsis(string $str, int $len = 100): string {
    return strlen($str) > $len - 3 ? (substr($str, 0, $len - 3) . '...') : $str;
  }

  /**
   * Truncate to $maxLen characters, breaking at the last word boundary.
   *
   * Appends $suffix (default '…') when truncation occurs.
   *
   *   TaphraString::truncate('The quick brown fox', 12) // 'The quick…'
   *
   * @param string $str
   * @param int    $maxLen  Maximum character count including suffix
   * @param string $suffix
   * @return string
   */
  public static function truncate(string $str, int $maxLen = 100, string $suffix = '…'): string {
    if (strlen($str) <= $maxLen) {
      return $str;
    }
    $cutAt = $maxLen - strlen($suffix);
    // Walk back to the last space to avoid splitting mid-word
    $pos = strrpos(substr($str, 0, $cutAt), ' ');
    if ($pos !== false) {
      $cutAt = $pos;
    }
    return rtrim(substr($str, 0, $cutAt)) . $suffix;
  }

  /**
   * Strip HTML tags from $html, then truncate to $maxLen characters.
   *
   * Useful for generating meta descriptions or search result snippets.
   *
   *   TaphraString::excerpt('<p>Hello <b>world</b>!</p>', 8) // 'Hello…'
   *
   * @param string $html
   * @param int    $maxLen
   * @param string $suffix
   * @return string
   */
  public static function excerpt(string $html, int $maxLen = 200, string $suffix = '…'): string {
    $text = self::simpleHtmlToText($html);
    $text = self::normalize($text);
    return self::truncate(trim($text), $maxLen, $suffix);
  }

  // ── Case conversions ───────────────────────────────────────────────────────

  /**
   * Convert a string to StudlyCaps / PascalCase.
   *
   *   TaphraString::studlyCaps('foo-bar baz') // 'FooBarBaz'
   *
   * @param string $string
   * @return string
   */
  public static function studlyCaps(string $string): string {
    return Inflector::getInstance()->studlyCaps(
      Inflector::getInstance()->slug($string)
    );
  }

  /**
   * Convert a string to camelCase.
   *
   *   TaphraString::camel('foo_bar_baz')    // 'fooBarBaz'
   *   TaphraString::camel('Foo Bar Baz')    // 'fooBarBaz'
   *   TaphraString::camel('foo-bar-baz')    // 'fooBarBaz'
   *
   * @param string $str
   * @return string
   */
  public static function camel(string $str): string {
    return lcfirst(self::studlyCaps($str));
  }

  /**
   * Convert a StudlyCaps or camelCase string to snake_case.
   *
   *   TaphraString::snake('FooBarBaz')  // 'foo_bar_baz'
   *   TaphraString::snake('fooBarBaz')  // 'foo_bar_baz'
   *   TaphraString::snake('foo-bar')    // 'foo_bar'
   *
   * @param string $str
   * @return string
   */
  public static function snake(string $str): string {
    // Insert underscores before uppercase letters preceded by lowercase/digits
    $str = preg_replace('/([a-z\d])([A-Z])/', '$1_$2', $str);
    // Replace hyphens and spaces with underscores, then lower-case
    return strtolower(str_replace(array('-', ' '), '_', $str));
  }

  /**
   * Convert a string to a URL-friendly slug.
   *
   *   TaphraString::slug('Hello, World!')  // 'hello-world'
   *   TaphraString::slug('Déjà vu')        // 'deja-vu'
   *
   * @param string $str
   * @param string $separator
   * @return string
   */
  public static function slug(string $str, string $separator = '-'): string {
    // Transliterate accented characters to ASCII equivalents
    if (function_exists('iconv')) {
      $ascii = iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $str);
      if ($ascii !== false) {
        $str = $ascii;
      }
    }
    $str = strtolower($str);
    // Replace non-alphanumeric characters with the separator
    $str = preg_replace('/[^a-z0-9]+/', $separator, $str);
    return trim($str, $separator);
  }

  // ── Whitespace & HTML ──────────────────────────────────────────────────────

  /**
   * Collapse multiple consecutive whitespace characters into a single space.
   *
   * @param string $str
   * @return string
   */
  public static function normalize(string $str): string {
    return preg_replace('/\s+/', ' ', $str);
  }

  /**
   * Convert simple HTML to plain text.
   *
   * Replaces block-level line-break elements with newlines, then strips all
   * remaining tags.
   *
   * @param string $html
   * @return string
   */
  public static function simpleHtmlToText(string $html): string {
    return str_replace(
      array('<br>', '<br/>', '<br />', '<p>'),
      "\n",
      strip_tags($html, '<br><p>')
    );
  }

  /**
   * Escape a single character in a string (legacy helper).
   *
   * For HTML output use the global e() helper or htmlspecialchars() instead.
   *
   * @param string $str
   * @param string $char     Character to escape
   * @param string $replace  Replacement string
   * @return string
   */
  public static function escape(string $str, string $char = "'", string $replace = "\\'"): string {
    return str_replace($char, $replace, $str);
  }

}

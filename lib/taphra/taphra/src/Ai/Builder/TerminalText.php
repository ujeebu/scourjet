<?php
namespace Taphra\Ai\Builder;

use Symfony\Component\Console\Formatter\OutputFormatter;

/**
 * Makes model-written text safe to print on a terminal.
 *
 * Text from the model (file content, paths, commands, summaries) must not
 * be able to move the cursor, erase lines, hide text, change colours or
 * reorder characters, or an approval prompt could show something other
 * than what will be written or run. So every character that is not
 * visible text is replaced by a visible escape:
 *
 *   - control characters (Unicode Cc): C0 controls and DEL, except tab
 *     and line feed, and the C1 controls;
 *   - format characters (Cf): bidi overrides and isolates, zero-width
 *     space and joiners, the byte order mark, soft hyphens, invisible
 *     operators, tag characters, interlinear annotation marks, ...;
 *   - line and paragraph separators (Zl, Zp: U+2028, U+2029);
 *   - private-use characters (Co), which render as anything a font wants;
 *   - the invisible Hangul and Braille fillers, which are letters by
 *     category but print nothing;
 *   - invalid UTF-8 bytes.
 *
 * Windows line endings (CR LF) become plain line feeds; a lone CR is shown
 * as \r and ESC as \e.
 */
final class TerminalText
{
    /** Everything that is escaped, as one Unicode character class. */
    private const INVISIBLE = '/[\p{Cc}\p{Cf}\p{Co}\p{Zl}\p{Zp}\x{115F}\x{1160}\x{3164}\x{FFA0}\x{2800}]/u';

    /** Visible, plain text: no control or invisible characters survive. */
    public static function clean(string $text): string
    {
        $text = str_replace("\r\n", "\n", $text);
        if (!mb_check_encoding($text, 'UTF-8')) {
            $text = self::escapeInvalidUtf8($text);
        }

        return preg_replace_callback(self::INVISIBLE, static function (array $m): string {
            $char = $m[0];
            if ($char === "\n" || $char === "\t") {
                return $char;
            }
            if ($char === "\r") {
                return '\r';
            }
            if ($char === "\x1b") {
                return '\e';
            }
            $code = mb_ord($char, 'UTF-8');
            return $code < 0x80 ? sprintf('\x%02x', $code) : sprintf('\u{%04X}', $code);
        }, $text) ?? '';
    }

    /** clean() and then escape for Symfony Console tags, for writeln(). */
    public static function forConsole(string $text): string
    {
        return OutputFormatter::escape(self::clean($text));
    }

    /** True when clean() would change the text (apart from CR LF line endings). */
    public static function hasControlCharacters(string $text): bool
    {
        $text = str_replace("\r\n", "\n", $text);
        return self::clean($text) !== $text;
    }

    /**
     * Replace each byte that is not part of a valid UTF-8 sequence with a visible \xNN escape,
     * keeping every valid sequence as it is.
     */
    private static function escapeInvalidUtf8(string $text): string
    {
        $out = '';
        $len = strlen($text);
        for ($i = 0; $i < $len;) {
            // Take the longest valid UTF-8 sequence (1 to 4 bytes) starting here.
            $taken = false;
            for ($n = 4; $n >= 1; $n--) {
                $chunk = substr($text, $i, $n);
                if (strlen($chunk) === $n && mb_check_encoding($chunk, 'UTF-8') && ($n === 1 ? ord($chunk) < 0x80 : true)) {
                    $out  .= $chunk;
                    $i    += $n;
                    $taken = true;
                    break;
                }
            }
            if (!$taken) {
                $out .= sprintf('\x%02x', ord($text[$i]));
                $i++;
            }
        }
        return $out;
    }
}

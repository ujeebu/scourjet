<?php
namespace Taphra;

/**
 * Wraps a string that is already HTML-safe and must not be double-escaped.
 *
 * The View escapes top-level string variables, and e(), the HtmlHelper and
 * HtmlElement escape what they print. Wrap a value in SafeString to pass it
 * through unescaped: use it only for content you have already sanitised
 * (output from an HTML helper, rich text cleaned by HtmlSanitizer, etc.).
 *
 * Example (in a controller):
 *   $this->htmlContent = new SafeString($trustedHtml);
 *
 * Example (in a view, escape explicitly when needed):
 *   <?= SafeString::escape($userInput) ?>   // → htmlspecialchars()
 *   <?= $this->htmlContent ?>               // already safe — no escaping
 */
class SafeString
{
    /** @var string */
    private $value;

    /** Wrap HTML you trust; it is printed exactly as given, never escaped. */
    public function __construct(string $value)
    {
        $this->value = $value;
    }

    /** The wrapped HTML, unchanged. */
    public function __toString(): string
    {
        return $this->value;
    }

    /**
     * Escape a raw string for safe HTML output (htmlspecialchars with
     * ENT_QUOTES). A string the View already escaped is returned as is, so
     * a view variable is never escaped twice.
     */
    public static function escape(string $value, string $encoding = 'UTF-8'): string
    {
        if (View::isAutoEscaped($value)) {
            return $value;
        }
        return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, $encoding);
    }

    /**
     * Wrap a string that is already safe (no escaping performed).
     */
    public static function raw(string $value): self
    {
        return new self($value);
    }
}

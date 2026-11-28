<?php
namespace Taphra;

/**
 * Wraps a string that is already HTML-safe and must not be double-escaped.
 *
 * The View class auto-escapes all controller variables with htmlspecialchars().
 * Wrap a value in SafeString to pass it through unescaped — use only for
 * content you have already sanitised (e.g. output from an HTML helper, a
 * trusted Rich-Text field that has been cleaned by HTMLPurifier, etc.).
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

    public function __construct(string $value)
    {
        $this->value = $value;
    }

    public function __toString(): string
    {
        return $this->value;
    }

    /**
     * Escape a raw string for safe HTML output.
     * Convenience alias for htmlspecialchars().
     */
    public static function escape(string $value, string $encoding = 'UTF-8'): string
    {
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

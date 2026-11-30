<?php
namespace Taphra\Http;

/**
 * Fluent wrapper around a validation error map.
 *
 * Errors are keyed by field name; each field holds an array of message strings.
 *
 * Controllers set $this->errors = new ErrorBag($v->errors()) and the view
 * receives it as $errors.  The global error() helper reads from the current
 * bag set via ErrorBag::setCurrent().
 *
 * Usage in a view:
 *
 *   <?= error('email') ?>
 *   <?= error('email', '<span class="error">%s</span>') ?>
 *
 *   <?php if ($errors->has('email')): ?>
 *   <?= $errors->first('email') ?>
 *
 *   <?php if ($errors->any()): ?>
 *     <?php foreach ($errors->all() as $msg): ?>
 */
class ErrorBag
{
    /** @var array<string, string[]> */
    private $errors;

    /** @var self|null  Process-level current bag, read by the global error() helper. */
    private static $current = null;

    /**
     * @param array<string, string|string[]> $errors field => message or list of messages;
     *                                              a single message is wrapped in an array.
     */
    public function __construct(array $errors = [])
    {
        // Normalise: every field holds an array of strings
        $this->errors = array_map(function ($msgs) {
            return (array) $msgs;
        }, $errors);
    }

    // ── Querying ──────────────────────────────────────────────────────────────

    /** True when the field has at least one error. */
    public function has(string $field): bool
    {
        return !empty($this->errors[$field]);
    }

    /** First error message for a field, or empty string. Already HTML-escaped. */
    public function first(string $field): string
    {
        $msgs = $this->errors[$field] ?? [];
        return $msgs ? htmlspecialchars((string) $msgs[0], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') : '';
    }

    /** All error messages for a field (array of strings). */
    public function get(string $field): array
    {
        return $this->errors[$field] ?? [];
    }

    /** Flat list of all error messages across all fields. */
    public function all(): array
    {
        $flat = [];
        foreach ($this->errors as $msgs) {
            foreach ($msgs as $msg) {
                $flat[] = $msg;
            }
        }
        return $flat;
    }

    /** True when the bag contains any errors. */
    public function any(): bool
    {
        return !empty($this->errors);
    }

    /** Number of fields with errors. */
    public function count(): int
    {
        return count($this->errors);
    }

    /** Raw errors array. */
    public function toArray(): array
    {
        return $this->errors;
    }

    // ── Global current-bag registry (used by the error() helper) ─────────────

    /**
     * Register a bag as the process-level current bag.
     * Called automatically by Controller::validate() and Controller::withErrors().
     */
    public static function setCurrent(self $bag): void
    {
        self::$current = $bag;
    }

    /** Forget the current bag (a new request starts with no errors). */
    public static function reset(): void
    {
        self::$current = null;
    }

    /** Return the current bag, or an empty one if none was set. */
    public static function getCurrent(): self
    {
        // No bag set in this request: the errors a failed submission flashed
        // before redirecting here (empty when there are none).
        return self::$current ?? new self(FormFlash::errors());
    }

    /** Empty bag — useful as a default when a view may or may not have errors. */
    public static function empty(): self
    {
        return new self();
    }
}

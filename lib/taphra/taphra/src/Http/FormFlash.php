<?php
namespace Taphra\Http;

use Taphra\Session;

/**
 * Validation errors and old input carried from a failed form submission to
 * the page that shows the form again.
 *
 * Controller::validate() and Controller::withErrors() call put(). The data is
 * visible for the rest of that request (a form rendered again in place) and,
 * when that request did not show it (it redirected back), for the next request
 * that starts the session. After that it is dropped, so a later visit to the
 * form starts clean.
 *
 * The data lives in the session under _tphr_errors and _tphr_old (written
 * there so views, error() and old() can read it); _tphr_flash tracks its age.
 * Password-like fields are never stored as old input.
 */
final class FormFlash
{
    public const ERRORS = '_tphr_errors';
    public const OLD    = '_tphr_old';

    /** Age marker: 'new' when put(), 'shown' once a request could display it. */
    private const AGE = '_tphr_flash';

    /** Field names never kept as old input (matched anywhere in the name, any case). */
    private const SECRET_FIELDS = '/pass(word|wd|phrase)?|secret|token|cvv|cvc|card_?number|\bpin\b/i';

    /** Whether this request has already aged the data left by earlier requests. */
    private static bool $aged = false;

    /**
     * Store errors (and old input, without password-like fields) for the next
     * page. Starts the session: without one the data would be lost.
     *
     * @param array<string, mixed> $errors field => message(s)
     * @param array<string, mixed> $old    submitted input to show again
     */
    public static function put(array $errors, array $old = []): void
    {
        Session::start();
        self::age();

        $_SESSION[self::ERRORS] = $errors;
        $old = self::withoutSecrets($old);
        if ($old !== []) {
            $_SESSION[self::OLD] = $old;
        } else {
            unset($_SESSION[self::OLD]);
        }
        $_SESSION[self::AGE] = 'new';
    }

    /** @return array<string, mixed> the flashed errors (field => message(s)) */
    public static function errors(): array
    {
        self::beforeRead();
        $errors = $_SESSION[self::ERRORS] ?? [];
        return is_array($errors) ? $errors : [];
    }

    /** Read the flashed errors and remove them (they show once). */
    public static function pullErrors(): array
    {
        $errors = self::errors();
        unset($_SESSION[self::ERRORS]);
        return $errors;
    }

    /** @return array<string, mixed> the flashed old input */
    public static function old(): array
    {
        self::beforeRead();
        $old = $_SESSION[self::OLD] ?? [];
        return is_array($old) ? $old : [];
    }

    /** The flashed value of one field as a string, or null when none (or not a scalar). */
    public static function oldValue(string $name): ?string
    {
        $value = self::old()[$name] ?? null;
        return is_scalar($value) ? (string) $value : null;
    }

    /**
     * Age the data once per request: what an earlier request could already
     * show is dropped; what a redirect left unshown becomes visible now.
     * Session::start() calls this when it starts the session.
     */
    public static function age(): void
    {
        if (self::$aged) {
            return;
        }
        self::$aged = true;
        $age = $_SESSION[self::AGE] ?? null;
        if ($age === 'shown') {
            unset($_SESSION[self::ERRORS], $_SESSION[self::OLD], $_SESSION[self::AGE]);
        } elseif ($age === 'new') {
            $_SESSION[self::AGE] = 'shown';
        }
    }

    /** Worker mode: the next request ages the data again. */
    public static function reset(): void
    {
        self::$aged = false;
    }

    /** Remove password-like fields, at any depth. */
    public static function withoutSecrets(array $input): array
    {
        foreach ($input as $key => $value) {
            if (is_string($key) && preg_match(self::SECRET_FIELDS, $key)) {
                unset($input[$key]);
            } elseif (is_array($value)) {
                $input[$key] = self::withoutSecrets($value);
            }
        }
        return $input;
    }

    /**
     * Prepare a read: resume the visitor's session (never start a new one),
     * age the data and mark it as shown so the next request drops it.
     */
    private static function beforeRead(): void
    {
        Session::resume();
        self::age();
        // Read in the request that stored it (a form rendered again in place):
        // it has been shown, so the next request drops it.
        if (isset($_SESSION[self::AGE])) {
            $_SESSION[self::AGE] = 'shown';
        }
    }
}

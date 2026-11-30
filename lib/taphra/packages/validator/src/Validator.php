<?php
namespace Taphra;

/**
 * Fluent input validator.
 *
 * Usage:
 *   $v = Validator::make($_POST, [
 *       'email'    => 'required|email',
 *       'age'      => 'required|integer|min:18|max:120',
 *       'role'     => 'required|in:admin,editor,viewer',
 *       'password' => 'required|min:8',
 *       'confirm'  => 'required|confirmed:password',
 *       'slug'     => 'regex:/^[a-z0-9-]+$/',
 *   ]);
 *
 *   if ($v->fails()) {
 *       return $this->apiError(422, 'Validation failed', ['errors' => $v->errors()]);
 *   }
 *
 * Built-in rules: required, email, min, max, integer, numeric, boolean, url,
 *                 in, not_in, regex, confirmed, unique, min_digits, max_digits,
 *                 starts_with, ends_with, nullable, sometimes, date, alpha,
 *                 alpha_num, json
 *
 * Custom rules:
 *   Validator::extend('even', function($field, $value, $params, $data) {
 *       return ($value % 2 === 0);
 *   }, ':field must be an even number');
 *
 * ── The unique rule ───────────────────────────────────────────────────────────
 *
 *   'email' => 'unique:connection_name,table,column'
 *   'email' => 'unique:connection_name,table,column,except_column,except_value'
 *
 *   The unique rule requires a database resolver to be registered. When used
 *   inside the Taphra framework this is wired automatically. When used
 *   standalone, register a resolver before validating:
 *
 *   Validator::setDatabaseResolver(function(string $connection) {
 *       return new PDO('sqlite:app.db'); // or any object with query(sql, bindings)
 *   });
 *
 *   The resolver may return a PDO, a Taphra DatabaseConnection, or any object
 *   with query(string $sql, array $bindings): array that returns rows with a
 *   `cnt` column. Without a resolver the unique rule throws a LogicException:
 *   a uniqueness check that cannot run never reports success.
 *
 * ── Rule semantics ────────────────────────────────────────────────────────────
 *
 *   min / max   numbers (int or float values, or numeric strings on a field that
 *               also has the integer or numeric rule) compare by value; strings
 *               compare by character count; arrays compare by element count.
 *   url         http, https and ftp URLs only; list other schemes explicitly,
 *               e.g. url:https or url:http,https,mailto.
 *   arrays      fail every rule that expects a single value (email, url, in,
 *               regex, ...); required, min, max, confirmed and custom rules
 *               receive the array.
 *   unknown     a rule name that is neither built in nor registered with
 *               extend() throws an InvalidArgumentException.
 */
class Validator
{
    /** Rule names handled by the validator itself (custom rules come from extend()). */
    private const BUILT_IN_RULES = [
        'required', 'nullable', 'sometimes', 'email', 'integer', 'numeric', 'boolean',
        'string', 'url', 'alpha', 'alpha_num', 'json', 'date', 'min', 'max', 'min_digits',
        'max_digits', 'in', 'not_in', 'regex', 'confirmed', 'starts_with', 'ends_with',
        'unique', 'phone', 'domain',
    ];

    /** Rules that accept an array value (everything else expects a single value). */
    private const ARRAY_RULES = ['min', 'max', 'confirmed'];

    /** URL schemes the url rule accepts when no scheme list is given. */
    private const DEFAULT_URL_SCHEMES = ['http', 'https', 'ftp'];

    /** @var array<string, mixed> Input data being validated */
    private $data;

    /** @var array<string, string|string[]> Rule definitions */
    private $rules;

    /** @var array<string, string[]> Accumulated error messages per field */
    private $errors = [];

    /** @var bool Whether validate() has been called */
    private $validated = false;

    /** @var array<string, callable> Custom rule callbacks registered via extend() */
    private static $customRules = [];

    /** @var array<string, string> Error message templates for custom rules */
    private static $customMessages = [];

    /**
     * Optional callable that resolves a named database connection.
     * Signature: function(string $connectionName): object
     * The returned object must have a query(string $sql, array $bindings): array method.
     *
     * @var callable|null
     */
    private static $databaseResolver = null;

    // -------------------------------------------------------------------------
    // Factory
    // -------------------------------------------------------------------------

    /**
     * Create a validator instance.
     *
     * @param array<string, mixed>              $data   Input data (e.g. $_POST or parsed body)
     * @param array<string, string|string[]>    $rules  ['field' => 'rule1|rule2:arg1,arg2', ...]
     * @return static
     */
    public static function make(array $data, array $rules): self
    {
        $v = new self();
        $v->data  = $data;
        $v->rules = $rules;
        return $v;
    }

    // -------------------------------------------------------------------------
    // Custom rule registration
    // -------------------------------------------------------------------------

    /**
     * Register a custom validation rule.
     *
     * @param string   $name     Rule name (used in rule strings)
     * @param callable $callback function($field, $value, $params, $data): bool
     * @param string   $message  Error template; use :field, :param0, :param1, …
     */
    public static function extend(string $name, callable $callback, string $message = ':field is invalid'): void
    {
        self::$customRules[$name]    = $callback;
        self::$customMessages[$name] = $message;
    }

    /**
     * Register the database resolver used by the unique rule.
     *
     * @param callable $resolver function(string $connectionName): object
     */
    public static function setDatabaseResolver(callable $resolver): void
    {
        self::$databaseResolver = $resolver;
    }

    // -------------------------------------------------------------------------
    // Execution
    // -------------------------------------------------------------------------

    /**
     * Run all rules. May be called multiple times safely (idempotent).
     *
     * @return $this
     */
    public function validate(): self
    {
        if ($this->validated) {
            return $this;
        }
        $this->validated = true;
        $this->errors    = [];

        foreach ($this->rules as $field => $ruleSet) {
            $ruleList = is_array($ruleSet) ? $ruleSet : explode('|', $ruleSet);
            $value    = $this->data[$field] ?? null;

            // Parse every rule up front so a misspelt or unregistered rule
            // throws even when the field is empty and the rule would be skipped.
            $parsed = [];
            foreach ($ruleList as $ruleStr) {
                $ruleStr = trim((string) $ruleStr);
                if ($ruleStr === '') {
                    continue;
                }
                $parsed[] = $this->parseRule($ruleStr);
            }
            foreach ($parsed as [$ruleName]) {
                if (!in_array($ruleName, self::BUILT_IN_RULES, true) && !isset(self::$customRules[$ruleName])) {
                    throw new \InvalidArgumentException(
                        "Unknown validation rule '{$ruleName}' on field '{$field}'. "
                        . 'Register it with Validator::extend() or fix the rule name.'
                    );
                }
            }
            $numericField = false;
            foreach ($parsed as [$ruleName]) {
                if ($ruleName === 'integer' || $ruleName === 'numeric') {
                    $numericField = true;
                }
            }

            foreach ($parsed as [$ruleName, $params]) {

                // 'nullable': if field is null/empty, skip all subsequent rules
                if ($ruleName === 'nullable') {
                    if ($value === null || $value === '') {
                        break;
                    }
                    continue;
                }

                // 'sometimes': only validate if field is present in data
                if ($ruleName === 'sometimes') {
                    if (!array_key_exists($field, $this->data)) {
                        break;
                    }
                    continue;
                }

                // 'required' failure short-circuits remaining rules for that field
                if ($ruleName === 'required') {
                    if (!$this->applyRequired($field, $value)) {
                        break;
                    }
                    continue;
                }

                // Skip non-required rules when field is absent/empty
                if ($value === null || $value === '') {
                    continue;
                }

                $passed = $this->applyRule($ruleName, $field, $value, $params, $numericField);
                if (!$passed) {
                    $this->addError($field, $ruleName, $params);
                }
            }
        }

        return $this;
    }

    /**
     * Whether every rule passed; runs validate() first if it has not run.
     *
     * @throws \InvalidArgumentException When a rule name is unknown (see validate()).
     */
    public function passes(): bool
    {
        $this->validate();
        return empty($this->errors);
    }

    /** Whether at least one rule failed; the opposite of passes(). */
    public function fails(): bool
    {
        return !$this->passes();
    }

    /**
     * @return array<string, string[]>  ['field' => ['Error message', ...], ...]
     */
    public function errors(): array
    {
        $this->validate();
        return $this->errors;
    }

    /**
     * Return the first error message for a field, or null.
     */
    public function firstError(string $field): ?string
    {
        $this->validate();
        return isset($this->errors[$field][0]) ? $this->errors[$field][0] : null;
    }

    // -------------------------------------------------------------------------
    // Rule dispatch
    // -------------------------------------------------------------------------

    private function applyRequired(string $field, $value): bool
    {
        $present = $value !== null && $value !== '' && $value !== [];
        if (!$present) {
            $this->errors[$field][] = "The {$field} field is required.";
        }
        return $present;
    }

    /**
     * Check one rule against a present, non-empty value. A custom rule gets
     * the raw value; a built-in single-value rule fails for an array or
     * object. $numericField makes min/max compare the number itself rather
     * than the string length.
     *
     * @param list<string> $params the rule's comma-separated arguments
     */
    private function applyRule(string $rule, string $field, $value, array $params, bool $numericField = false): bool
    {
        // Custom rules registered via extend() receive the raw value, arrays included.
        if (!in_array($rule, self::BUILT_IN_RULES, true)) {
            return (bool) (self::$customRules[$rule])($field, $value, $params, $this->data);
        }

        // A list or object never satisfies a rule that expects a single value.
        if (!is_scalar($value) && !in_array($rule, self::ARRAY_RULES, true)) {
            return false;
        }

        switch ($rule) {
            case 'email':
                return filter_var($value, FILTER_VALIDATE_EMAIL) !== false;

            case 'integer':
                return filter_var($value, FILTER_VALIDATE_INT) !== false;

            case 'numeric':
                return is_numeric($value);

            case 'string':
                // Text only: a JSON number, boolean or list is not text, even when min/max would accept its size.
                return is_string($value);

            case 'boolean':
                return in_array($value, [true, false, 0, 1, '0', '1', 'true', 'false'], true);

            case 'url':
                return $this->isAllowedUrl((string) $value, $params);

            case 'alpha':
                return ctype_alpha((string) $value);

            case 'alpha_num':
                return ctype_alnum((string) $value);

            case 'json':
                json_decode((string) $value);
                return json_last_error() === JSON_ERROR_NONE;

            case 'date':
                return strtotime((string) $value) !== false;

            case 'min':
                return $this->measure($value, $numericField) >= (float) ($params[0] ?? 0);

            case 'max':
                return $this->measure($value, $numericField) <= (float) ($params[0] ?? PHP_INT_MAX);

            case 'min_digits':
                return mb_strlen(preg_replace('/\D/', '', (string) $value)) >= (int) ($params[0] ?? 0);

            case 'max_digits':
                return mb_strlen(preg_replace('/\D/', '', (string) $value)) <= (int) ($params[0] ?? PHP_INT_MAX);

            case 'in':
                return in_array((string) $value, $params, true);

            case 'not_in':
                return !in_array((string) $value, $params, true);

            case 'regex':
                $pattern = implode(',', $params); // rejoin in case pattern had commas
                return (bool) preg_match($pattern, (string) $value);

            case 'confirmed':
                $otherField = $params[0] ?? ($field . '_confirmation');
                $other      = $this->data[$otherField] ?? null;
                return $value === $other;

            case 'starts_with':
                return strncmp((string) $value, (string) ($params[0] ?? ''), mb_strlen((string) ($params[0] ?? ''))) === 0;

            case 'ends_with':
                $suffix = (string) ($params[0] ?? '');
                return $suffix === '' || substr((string) $value, -mb_strlen($suffix)) === $suffix;

            case 'unique':
                return $this->applyUnique($field, $value, $params);

            case 'phone':
                $digits = preg_replace('/\D/', '', (string) $value);
                $min    = (int) ($params[0] ?? 7);
                $max    = (int) ($params[1] ?? 15);
                return strlen($digits) >= $min && strlen($digits) <= $max;

            case 'domain':
                return (bool) preg_match('/^((?!-)[A-Za-z0-9-]{1,63}(?<!-)\.)+[A-Za-z]{2,6}$/', (string) $value);
        }

        return false;
    }

    /**
     * The size min and max compare against: the element count of an array,
     * the value of a number (an int or float, or a numeric string on a field
     * that also has the integer or numeric rule), else the character count.
     */
    private function measure($value, bool $numericField): float
    {
        if (is_array($value)) {
            return (float) count($value);
        }
        if (is_int($value) || is_float($value)) {
            return (float) $value;
        }
        if ($numericField && is_numeric($value)) {
            return (float) $value;
        }
        return (float) mb_strlen((string) $value);
    }

    /**
     * True when $value is a well-formed URL whose scheme is in $schemes
     * (http, https and ftp when the rule lists none). Blocks javascript:,
     * data:, vbscript: and any other scheme not asked for.
     *
     * @param string[] $schemes
     */
    private function isAllowedUrl(string $value, array $schemes): bool
    {
        if (filter_var($value, FILTER_VALIDATE_URL) === false) {
            return false;
        }
        $scheme = parse_url($value, PHP_URL_SCHEME);
        if (!is_string($scheme) || $scheme === '') {
            return false;
        }
        $allowed = array_values(array_filter(array_map(
            static fn($s) => strtolower(trim((string) $s)),
            $schemes
        ), static fn($s) => $s !== ''));
        if ($allowed === []) {
            $allowed = self::DEFAULT_URL_SCHEMES;
        }
        return in_array(strtolower($scheme), $allowed, true);
    }

    /**
     * unique:connection,table,column[,exceptColumn,exceptValue]
     *
     * Requires a database resolver registered via setDatabaseResolver() (the
     * framework registers one). Throws when the rule is malformed or no
     * resolver exists; database errors propagate.
     */
    private function applyUnique(string $field, $value, array $params): bool
    {
        if (self::$databaseResolver === null && class_exists('Taphra\\PackageWiring')) {
            \Taphra\PackageWiring::applyTo(self::class);
        }
        if (count($params) < 3) {
            throw new \InvalidArgumentException(
                "The unique rule on field '{$field}' needs connection,table,column[,except_column,except_value]."
            );
        }
        if (self::$databaseResolver === null) {
            throw new \LogicException(
                "The unique rule on field '{$field}' needs a database resolver: call Validator::setDatabaseResolver()."
            );
        }

        [$connection, $table, $column] = array_map('trim', array_slice($params, 0, 3));
        $exceptColumn = isset($params[3]) ? trim($params[3]) : null;
        $exceptValue  = $params[4] ?? null;

        self::assertIdentifier($table, true);
        self::assertIdentifier($column, false);
        if ($exceptColumn !== null) {
            self::assertIdentifier($exceptColumn, false);
        }

        $db    = (self::$databaseResolver)($connection);
        $quote = self::identifierQuoter($db);

        $sql      = 'SELECT COUNT(*) AS cnt FROM ' . $quote($table) . ' WHERE ' . $quote($column) . ' = ?';
        $bindings = [$value];
        if ($exceptColumn !== null && $exceptValue !== null) {
            $sql       .= ' AND ' . $quote($exceptColumn) . ' != ?';
            $bindings[] = $exceptValue;
        }

        if ($db instanceof \PDO) {
            $st = $db->prepare($sql);
            $st->execute($bindings);
            $rows = $st->fetchAll(\PDO::FETCH_ASSOC);
        } elseif (method_exists($db, 'queryStatement')) {
            // Taphra DatabaseConnection: query()'s second argument is not the
            // bindings, so use the prepared-statement entry point directly.
            $rows = $db->queryStatement(['sqlWithParams' => $sql, 'values' => $bindings], true, false);
        } else {
            $rows = $db->query($sql, $bindings);
        }

        $first = is_array($rows) ? reset($rows) : false;
        if (is_array($first)) {
            $count = $first['cnt'] ?? $first['CNT'] ?? reset($first);
            if (is_numeric($count)) {
                return ((int) $count) === 0;
            }
        }
        throw new \UnexpectedValueException(
            "The unique rule on field '{$field}' could not read a row count from the database resolver."
        );
    }

    /** Table names may be schema-qualified (schema.table); columns may not. */
    private static function assertIdentifier(string $name, bool $allowSchema): void
    {
        $part = '[A-Za-z_][A-Za-z0-9_]*';
        $re   = $allowSchema ? "/^{$part}(\\.{$part})?$/" : "/^{$part}$/";
        if (!preg_match($re, $name)) {
            throw new \InvalidArgumentException("Invalid identifier '{$name}' in unique rule.");
        }
    }

    /**
     * How to quote identifiers for $db: its own quoteIdentifier() when it has
     * one, the PDO driver's style for a PDO, else MySQL backticks.
     */
    private static function identifierQuoter($db): callable
    {
        if (is_object($db) && method_exists($db, 'quoteIdentifier')) {
            return static fn(string $name): string => (string) $db->quoteIdentifier($name);
        }
        $open = $close = '`';
        if ($db instanceof \PDO) {
            $driver = (string) $db->getAttribute(\PDO::ATTR_DRIVER_NAME);
            if ($driver === 'pgsql' || $driver === 'sqlite') {
                $open = $close = '"';
            } elseif ($driver === 'sqlsrv' || $driver === 'dblib' || $driver === 'odbc') {
                [$open, $close] = ['[', ']'];
            }
        }
        return static fn(string $name): string => implode('.', array_map(
            static fn(string $p): string => $open . $p . $close,
            explode('.', $name)
        ));
    }

    // -------------------------------------------------------------------------
    // Helpers
    // -------------------------------------------------------------------------

    private function parseRule(string $ruleStr): array
    {
        $colonPos = strpos($ruleStr, ':');
        if ($colonPos === false) {
            return [$ruleStr, []];
        }
        $name   = substr($ruleStr, 0, $colonPos);
        $argStr = substr($ruleStr, $colonPos + 1);
        return [$name, explode(',', $argStr)];
    }

    /**
     * Add the message for a failed rule: the built-in text, else the custom
     * message from extend() with :field and :param0, :param1 ... filled in,
     * else a generic "is invalid". Messages are not HTML-escaped.
     *
     * @param list<string> $params
     */
    private function addError(string $field, string $rule, array $params): void
    {
        switch ($rule) {
            case 'email':       $this->errors[$field][] = "The {$field} must be a valid email address."; return;
            case 'integer':     $this->errors[$field][] = "The {$field} must be an integer."; return;
            case 'numeric':     $this->errors[$field][] = "The {$field} must be a number."; return;
            case 'boolean':     $this->errors[$field][] = "The {$field} must be true or false."; return;
            case 'url':         $this->errors[$field][] = "The {$field} must be a valid URL."; return;
            case 'alpha':       $this->errors[$field][] = "The {$field} may only contain letters."; return;
            case 'alpha_num':   $this->errors[$field][] = "The {$field} may only contain letters and numbers."; return;
            case 'json':        $this->errors[$field][] = "The {$field} must be a valid JSON string."; return;
            case 'date':        $this->errors[$field][] = "The {$field} must be a valid date."; return;
            case 'string':      $this->errors[$field][] = "The {$field} must be text."; return;
            case 'min':         $this->errors[$field][] = "The {$field} must be at least " . ($params[0] ?? '?') . "."; return;
            case 'max':         $this->errors[$field][] = "The {$field} may not be greater than " . ($params[0] ?? '?') . "."; return;
            case 'min_digits':  $this->errors[$field][] = "The {$field} must have at least " . ($params[0] ?? '?') . " digits."; return;
            case 'max_digits':  $this->errors[$field][] = "The {$field} may not have more than " . ($params[0] ?? '?') . " digits."; return;
            case 'in':          $this->errors[$field][] = "The selected {$field} is invalid."; return;
            case 'not_in':      $this->errors[$field][] = "The selected {$field} is invalid."; return;
            case 'regex':       $this->errors[$field][] = "The {$field} format is invalid."; return;
            case 'confirmed':   $this->errors[$field][] = "The {$field} confirmation does not match."; return;
            case 'starts_with': $this->errors[$field][] = "The {$field} must start with " . ($params[0] ?? '?') . "."; return;
            case 'ends_with':   $this->errors[$field][] = "The {$field} must end with " . ($params[0] ?? '?') . "."; return;
            case 'unique':      $this->errors[$field][] = "The {$field} has already been taken."; return;
            case 'phone':       $this->errors[$field][] = "The {$field} must be a valid phone number."; return;
            case 'domain':      $this->errors[$field][] = "The {$field} must be a valid domain name."; return;
        }

        if (isset(self::$customMessages[$rule])) {
            $msg = str_replace(':field', $field, self::$customMessages[$rule]);
            foreach ($params as $i => $p) {
                $msg = str_replace(":param{$i}", $p, $msg);
            }
            $this->errors[$field][] = $msg;
            return;
        }

        $this->errors[$field][] = "The {$field} is invalid.";
    }
}

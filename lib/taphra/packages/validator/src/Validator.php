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
 *       return MyApp\\DB::connection($connection); // returns an object with query(sql, bindings)
 *   });
 *
 *   If no resolver is registered, the unique rule passes silently.
 */
class Validator
{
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

            foreach ($ruleList as $ruleStr) {
                $ruleStr = trim($ruleStr);
                if ($ruleStr === '') {
                    continue;
                }

                [$ruleName, $params] = $this->parseRule($ruleStr);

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

                $passed = $this->applyRule($ruleName, $field, $value, $params);
                if (!$passed) {
                    $this->addError($field, $ruleName, $params);
                }
            }
        }

        return $this;
    }

    public function passes(): bool
    {
        $this->validate();
        return empty($this->errors);
    }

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

    private function applyRule(string $rule, string $field, $value, array $params): bool
    {
        switch ($rule) {
            case 'email':
                return filter_var($value, FILTER_VALIDATE_EMAIL) !== false;

            case 'integer':
                return filter_var($value, FILTER_VALIDATE_INT) !== false;

            case 'numeric':
                return is_numeric($value);

            case 'boolean':
                return in_array($value, [true, false, 0, 1, '0', '1', 'true', 'false'], true);

            case 'url':
                return filter_var($value, FILTER_VALIDATE_URL) !== false;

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
                $min = (float) ($params[0] ?? 0);
                return is_numeric($value) ? ((float) $value >= $min) : (mb_strlen((string) $value) >= $min);

            case 'max':
                $max = (float) ($params[0] ?? PHP_INT_MAX);
                return is_numeric($value) ? ((float) $value <= $max) : (mb_strlen((string) $value) <= $max);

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

            default:
                // Custom rules registered via extend()
                if (isset(self::$customRules[$rule])) {
                    return (bool) (self::$customRules[$rule])($field, $value, $params, $this->data);
                }
                return true; // Unknown rule: pass silently
        }
    }

    /**
     * unique:connection,table,column[,exceptColumn,exceptValue]
     *
     * Requires a database resolver registered via setDatabaseResolver().
     * Passes silently if no resolver is available (safe standalone default).
     */
    private function applyUnique(string $field, $value, array $params): bool
    {
        if (self::$databaseResolver === null) {
            \Taphra\PackageWiring::applyTo(self::class);
        }
        if (self::$databaseResolver === null || count($params) < 3) {
            return true;
        }

        [$connection, $table, $column] = $params;
        $exceptColumn = $params[3] ?? null;
        $exceptValue  = $params[4] ?? null;

        try {
            $db  = (self::$databaseResolver)($connection);
            $sql = "SELECT COUNT(*) AS cnt FROM `{$table}` WHERE `{$column}` = ?";
            $bindings = [$value];
            if ($exceptColumn !== null && $exceptValue !== null) {
                $sql       .= " AND `{$exceptColumn}` != ?";
                $bindings[] = $exceptValue;
            }
            $res = $db->query($sql, $bindings);
            if ($res && isset($res[0]['cnt'])) {
                return ((int) $res[0]['cnt']) === 0;
            }
        } catch (\Exception $e) {
            // DB unavailable — pass
        }

        return true;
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

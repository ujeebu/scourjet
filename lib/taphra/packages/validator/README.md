# taphra/validator

Fluent input validator for PHP. Zero dependencies — requires only `ext-mbstring`.

---

## Requirements

- PHP 8.2+
- `ext-mbstring`

---

## Installation

```bash
composer require taphra/validator
```

---

## Quick start

```php
use Taphra\Validator;

$v = Validator::make($_POST, [
    'email'    => 'required|email',
    'age'      => 'required|integer|min:18|max:120',
    'role'     => 'required|in:admin,editor,viewer',
    'password' => 'required|min:8',
    'confirm'  => 'required|confirmed:password',
    'slug'     => 'regex:/^[a-z0-9-]+$/',
]);

if ($v->fails()) {
    // ['email' => ['The email must be a valid email address.'], ...]
    return ['errors' => $v->errors()];
}
```

---

## Built-in rules

| Rule | Description | Example |
|---|---|---|
| `required` | Field must be present and non-empty | `required` |
| `nullable` | If field is null/empty, skip remaining rules | `nullable\|email` |
| `sometimes` | Only validate if field is present in input | `sometimes\|required` |
| `email` | Valid email format | `email` |
| `url` | Valid URL | `url` |
| `integer` | Integer value | `integer` |
| `numeric` | Numeric value (int or float) | `numeric` |
| `boolean` | Truthy/falsy: `true`, `false`, `0`, `1`, `"0"`, `"1"` | `boolean` |
| `alpha` | Letters only | `alpha` |
| `alpha_num` | Letters and numbers only | `alpha_num` |
| `date` | Parseable date string | `date` |
| `json` | Valid JSON string | `json` |
| `min` | Numeric: ≥ value; string: min length | `min:18` |
| `max` | Numeric: ≤ value; string: max length | `max:255` |
| `min_digits` | Minimum number of digit characters | `min_digits:6` |
| `max_digits` | Maximum number of digit characters | `max_digits:10` |
| `in` | Value must be in the given list | `in:admin,editor,viewer` |
| `not_in` | Value must not be in the given list | `not_in:banned,suspended` |
| `confirmed` | Must match another field | `confirmed:password_confirmation` |
| `regex` | Must match a regex pattern | `regex:/^[a-z]+$/` |
| `starts_with` | String must start with value | `starts_with:https` |
| `ends_with` | String must end with value | `ends_with:.com` |
| `phone` | Digit-count within range (default 7–15) | `phone` or `phone:10,10` |
| `domain` | Valid domain name | `domain` |
| `unique` | No existing row in a database table | `unique:main,users,email` |

---

## Result API

```php
$v = Validator::make($data, $rules)->validate();

$v->passes();               // bool — true if all rules pass
$v->fails();                // bool — true if any rule fails
$v->errors();               // array<string, string[]> — all errors per field
$v->firstError('email');    // ?string — first error for a field, or null
```

`validate()` is idempotent — calling it multiple times is safe.

---

## Custom rules

```php
Validator::extend(
    'even',
    function (string $field, mixed $value, array $params, array $data): bool {
        return ((int) $value % 2 === 0);
    },
    ':field must be an even number'
);

// Error templates support :field, :param0, :param1, …
Validator::extend('between', function ($field, $value, $params) {
    return $value >= $params[0] && $value <= $params[1];
}, ':field must be between :param0 and :param1');
```

---

## Array and pipe rule syntax

Rules can be declared as pipe-separated strings or as arrays — both are equivalent:

```php
// Pipe string
$rules = ['email' => 'required|email'];

// Array of strings
$rules = ['email' => ['required', 'email']];
```

---

## The `unique` rule (database validation)

`unique` checks that no row with the given column value exists in the named table:

```
'email' => 'unique:connection_name,table,column'
'email' => 'unique:connection_name,table,column,except_column,except_value'
```

The rule requires a database resolver. Inside the Taphra framework this is wired automatically. Standalone:

```php
Validator::setDatabaseResolver(function (string $connection): object {
    return MyApp\DB::connection($connection);
    // returned object must have: query(string $sql, array $bindings): array
});
```

If no resolver is registered the `unique` rule passes silently — safe for standalone use.

---

## `nullable` and `sometimes`

```php
// nullable — skip all validation if the field is empty (optional fields)
$rules = ['bio' => 'nullable|max:500'];

// sometimes — only validate if the field is present in the input array at all
$rules = ['legacy_field' => 'sometimes|required|integer'];
```

---

## Package layout

```
packages/validator/
  composer.json
  src/
    Validator.php    # Taphra\Validator — single class, no dependencies
```

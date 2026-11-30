<?php
namespace Taphra;

/**
 * A typed, read-only view over a single input source ($_GET, $_POST, or merged).
 *
 * Returned by Request::from('get') / from('post') / from('input').
 * Provides the same type-casting methods as Request but scoped to one source.
 */
readonly class RequestBag
{
    /** @var array<string, mixed> */
    private readonly array $data;

    /**
     * @param array<string, mixed> $data  Snapshot of the source superglobal.
     */
    public function __construct(array $data)
    {
        $this->data = $data;
    }

    /**
     * Return the raw value for $name, or $default when absent.
     *
     * @param  string $name
     * @param  mixed  $default
     * @return mixed
     */
    public function get(string $name, mixed $default = null): mixed
    {
        return isset($this->data[$name]) ? $this->data[$name] : $default;
    }

    /**
     * Return the value cast to int, or $default when absent.
     *
     * @param  string $name
     * @param  int    $default
     * @return int
     */
    public function int(string $name, int $default = 0): int
    {
        $val = $this->get($name);
        return $val !== null ? (int) $val : $default;
    }

    /**
     * Return the value cast to float, or $default when absent.
     *
     * @param  string $name
     * @param  float  $default
     * @return float
     */
    public function float(string $name, float $default = 0.0): float
    {
        $val = $this->get($name);
        return $val !== null ? (float) $val : $default;
    }

    /**
     * Return the value trimmed to string, or $default when absent.
     *
     * @param  string $name
     * @param  string $default
     * @return string
     */
    public function str(string $name, string $default = ''): string
    {
        $val = $this->get($name);
        return $val !== null ? trim((string) $val) : $default;
    }

    /**
     * Return the value cast to bool, or $default when absent.
     *
     * Truthy: '1', 'true', 'on', 'yes' (case-insensitive).
     *
     * @param  string $name
     * @param  bool   $default
     * @return bool
     */
    public function bool(string $name, bool $default = false): bool
    {
        $val = $this->get($name);
        if ($val === null) {
            return $default;
        }
        return filter_var($val, FILTER_VALIDATE_BOOLEAN);
    }

    /**
     * Return the value as array, or $default when absent or not an array.
     *
     * Scalar values are wrapped in a single-element array.
     *
     * @param  string $name
     * @param  array  $default
     * @return array
     */
    public function array(string $name, array $default = []): array
    {
        $val = $this->get($name);
        if ($val === null) {
            return $default;
        }
        return is_array($val) ? $val : [$val];
    }

    /**
     * Return only the listed keys, missing keys filled with null.
     *
     * @param  string[] $keys
     * @return array<string, mixed>
     */
    public function only(array $keys): array
    {
        $result = [];
        foreach ($keys as $key) {
            $result[$key] = $this->get($key);
        }
        return $result;
    }

    /**
     * Return all values except the listed keys.
     *
     * @param  string[] $keys
     * @return array<string, mixed>
     */
    public function except(array $keys): array
    {
        return array_diff_key($this->data, array_flip($keys));
    }
}

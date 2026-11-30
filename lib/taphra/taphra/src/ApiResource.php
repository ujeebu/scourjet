<?php
namespace Taphra;

/**
 * Base class for API response transformation.
 *
 * Defines a single `transform()` contract: given one row (array), return
 * the shaped array that should appear in the JSON response. Keeps serialisation
 * logic out of controllers without requiring a heavyweight data-mapper.
 *
 * ## Usage
 *
 *   // app/Resources/UserResource.php
 *   class UserResource extends ApiResource {
 *       public function transform(array $row): array {
 *           return [
 *               'id'    => $row['id'],
 *               'name'  => $row['name'],
 *               'email' => $row['email'],
 *               'links' => ['self' => '/api/users/' . $row['id']],
 *           ];
 *       }
 *   }
 *
 *   // In a RestController action:
 *   return $this->resource(UserResource::class, $userRow);          // single item
 *   return $this->collection(UserResource::class, $users->toArray()); // array / collection
 *
 *   // Or use the static helpers directly:
 *   $array = UserResource::make($row)->toArray();
 *   $array = UserResource::collection($rows);
 */
abstract class ApiResource
{
    /** @var array<string, mixed> The raw data row being transformed. */
    protected $row;

    /**
     * @param array<string, mixed> $row Raw data row (DataStore row, query result, etc.)
     */
    /**
     * @param array<string, mixed>|object $row  A plain row, a DataStoreRow, or
     *                                          any object with toArray()
     */
    public function __construct(array|object $row)
    {
        $this->row = self::rowToArray($row);
    }

    /**
     * A row as a plain array: toArray() when the object has one (DataStoreRow,
     * a JsonSerializable), else its public properties. An (array) cast of an
     * object would also expose its private and protected properties under
     * mangled keys.
     *
     * @param  array<string, mixed>|object $row
     * @return array<string, mixed>
     */
    public static function rowToArray(array|object $row): array
    {
        if (is_array($row)) {
            return $row;
        }
        if (method_exists($row, 'toArray')) {
            return (array) $row->toArray();
        }
        if ($row instanceof \JsonSerializable) {
            $data = $row->jsonSerialize();
            return is_array($data) ? $data : [];
        }
        return get_object_vars($row);
    }

    // -------------------------------------------------------------------------
    // Contract
    // -------------------------------------------------------------------------

    /**
     * Transform a single raw row into the API representation.
     *
     * @param  array<string, mixed> $row
     * @return array<string, mixed>
     */
    abstract public function transform(array $row): array;

    // -------------------------------------------------------------------------
    // Instance helpers
    // -------------------------------------------------------------------------

    /**
     * Return the transformed array for this resource.
     *
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return $this->transform($this->row);
    }

    /**
     * Return a JSON string of the transformed resource.
     *
     * @param int $flags json_encode flags (default: JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)
     * @return string
     */
    public function toJson(int $flags = JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES): string
    {
        return (string) json_encode($this->toArray(), $flags);
    }

    // -------------------------------------------------------------------------
    // Static factories
    // -------------------------------------------------------------------------

    /**
     * Instantiate this resource for a single row.
     *
     * @param  array<string, mixed>|object $row  A plain row or a DataStoreRow
     * @return static
     */
    public static function make(array|object $row): self
    {
        return new static($row);
    }

    /**
     * Transform an iterable of rows using this resource class.
     *
     * Accepts plain arrays, DataStoreCollection, or any iterable. Each element
     * goes through rowToArray() (a DataStoreRow through its toArray()) before
     * transform().
     *
     * @param  iterable $rows
     * @return array<int, array<string, mixed>>
     */
    public static function collection(iterable $rows): array
    {
        $result = [];
        foreach ($rows as $row) {
            $result[] = (new static(is_object($row) || is_array($row) ? $row : [$row]))->toArray();
        }
        return $result;
    }
}

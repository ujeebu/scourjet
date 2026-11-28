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
    public function __construct(array $row)
    {
        $this->row = $row;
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
     * @param  array<string, mixed> $row
     * @return static
     */
    public static function make(array $row): self
    {
        return new static($row);
    }

    /**
     * Transform an iterable of rows using this resource class.
     *
     * Accepts plain arrays, DataStoreCollection, or any iterable.
     * Each element is normalised to an array before passing to transform().
     *
     * @param  iterable $rows
     * @return array<int, array<string, mixed>>
     */
    public static function collection(iterable $rows): array
    {
        $result = [];
        foreach ($rows as $row) {
            $row      = is_array($row) ? $row : (array) $row;
            $result[] = (new static($row))->toArray();
        }
        return $result;
    }
}

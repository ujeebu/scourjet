<?php
namespace Taphra;

use Taphra\DataStore;
use Taphra\DataStoreRow;
use Taphra\Criteria;
use Taphra\Http\ListQuery;

/**
 * Explicit base class for resource CRUD controllers.
 *
 * Declare three required components by overriding three abstract methods.
 * The default action implementations are deliberately thin and readable —
 * override any action to change behaviour for that resource.
 *
 * ## Minimal example
 *
 *   // app/Controllers/UserCrudController.php
 *   class UserCrudController extends AppCrudController {
 *       protected function datastoreClass(): string  { return UserDataStore::class; }
 *       protected function formRequestClass(): string { return UserFormRequest::class; }
 *       protected function resourceClass(): string   { return UserResource::class; }
 *   }
 *
 *   // app/Controllers/AppCrudController.php (extends framework class)
 *   class AppCrudController extends \Taphra\CrudController {}
 *
 * ## Routes snippet (routes.yml)
 *
 *   /api/users:            UserCrud/index
 *   /api/users/store:      UserCrud/store
 *   /api/users/:id:        UserCrud/show
 *   /api/users/:id/update: UserCrud/update
 *   /api/users/:id/destroy: UserCrud/destroy
 *
 * ## Override hooks instead of actions
 *
 *   class UserCrudController extends AppCrudController {
 *       // ... required methods ...
 *       protected function afterStore(array $row): void {
 *           Event::emit('user.created', $row);
 *       }
 *       protected function searchable(): array { return ['name', 'email']; }
 *       protected function sortable(): array   { return ['name', 'email', 'created_at']; }
 *   }
 *
 * ## Customising index queries
 *
 *   protected function indexConditions(): array { return ['active' => 1]; }
 */
abstract class CrudController extends RestController
{
    // ── Abstract contract ─────────────────────────────────────────────────────

    /**
     * Return the FQN of the DataStore subclass for this resource.
     * e.g. return UserDataStore::class;
     *
     * @return string
     */
    abstract protected function datastoreClass(): string;

    /**
     * Return the FQN of the FormRequest subclass used for store/update validation.
     * e.g. return UserFormRequest::class;
     *
     * @return string
     */
    abstract protected function formRequestClass(): string;

    /**
     * Return the FQN of the ApiResource subclass used for response transformation.
     * e.g. return UserResource::class;
     *
     * @return string
     */
    abstract protected function resourceClass(): string;

    // ── Overridable settings ──────────────────────────────────────────────────

    /** Rows per page for index(). @return int */
    protected function perPage(): int { return 20; }

    /**
     * Columns that can be searched via ?search=keyword in index().
     * Return an empty array to disable search.
     * @return string[]
     */
    protected function searchable(): array { return []; }

    /**
     * Columns that can be sorted via ?sort=col&dir=asc|desc in index().
     * Return an empty array to disable sorting.
     * @return string[]
     */
    protected function sortable(): array { return []; }

    /**
     * Default sort column for index(). Used when ?sort is absent or invalid.
     * @return string
     */
    protected function defaultSort(): string { return ''; }

    /**
     * Default sort direction for index(). 'asc' or 'desc'.
     * @return string
     */
    protected function defaultSortDir(): string { return 'asc'; }

    /**
     * Fixed WHERE conditions always applied in index().
     * Useful for scoping to the current user, tenant, status, etc.
     * @return array
     */
    protected function indexConditions(): array { return []; }

    // ── Default action implementations ────────────────────────────────────────

    /**
     * GET /resources — paginated list.
     *
     * Response shape: { "data": [...transformed items...], "meta": { pagination } }
     *
     * Override to return an HTML view or change the response envelope.
     */
    public function index(): string
    {
        $dsClass = $this->datastoreClass();
        $resClass = $this->resourceClass();

        $query = ListQuery::fromRequest()
            ->searchable($this->searchable())
            ->sortable($this->sortable(), $this->defaultSort(), $this->defaultSortDir());

        foreach ($this->indexConditions() as $field => $value) {
            $query->where($field, $value);
        }

        $page = $query->paginate(new $dsClass(), $this->perPage());

        // meta carries pagination numbers only: the raw rows must not bypass
        // the ApiResource.
        return $this->json([
            'data' => $resClass::collection(array_map([$this, 'rowToArray'], $page->items)),
            'meta' => $page->meta(),
        ]);
    }

    /**
     * GET /resources/:id — single resource.
     *
     * @param  mixed $id  Primary key value from the URL.
     */
    public function show(mixed $id): string
    {
        $dsClass  = $this->datastoreClass();
        $resClass = $this->resourceClass();

        $row = $this->findRow($id);
        if ($row === null) {
            return $this->apiError(404, 'Not found');
        }

        return $this->resource($resClass, $row);
    }

    /**
     * POST /resources — create a new resource.
     *
     * Validates via the declared FormRequest class; returns 422 on failure.
     */
    public function store(): string
    {
        $reqClass = $this->formRequestClass();
        $dsClass  = $this->datastoreClass();
        $resClass = $this->resourceClass();

        /** @var FormRequest $request */
        $request = $reqClass::fromGlobals();

        if ($request->fails()) {
            return $this->apiError(422, 'Validation failed', ['errors' => $request->errors()]);
        }

        $ds = new $dsClass();
        $ds->resetRecord();
        $ds->fill($request->validated());
        $newId = $ds->save();

        $row = ($newId === false || $newId === null) ? null : $this->findRow($newId);
        $this->afterStore($row ?? []);

        return $this->resource($resClass, $row ?? [], 201);
    }

    /**
     * PUT/PATCH /resources/:id — update a resource.
     *
     * @param  mixed $id  Primary key value from the URL.
     */
    public function update(mixed $id): string
    {
        $reqClass = $this->formRequestClass();
        $dsClass  = $this->datastoreClass();
        $resClass = $this->resourceClass();

        $row = $this->findRow($id);
        if ($row === null) {
            return $this->apiError(404, 'Not found');
        }

        /** @var FormRequest $request */
        $request = $reqClass::fromGlobals();

        if ($request->fails()) {
            return $this->apiError(422, 'Validation failed', ['errors' => $request->errors()]);
        }

        // Address the row by the key read from the database, not the raw URL value.
        $key = $this->rowKey($row);
        $ds  = new $dsClass();
        $ds->read($key);
        $ds->fill($request->validated());
        $ds->save();

        $updated = $this->findRow($key);
        $this->afterUpdate($updated ?? []);

        return $this->resource($resClass, $updated ?? []);
    }

    /**
     * DELETE /resources/:id — delete a resource.
     *
     * @param  mixed $id  Primary key value from the URL.
     */
    public function destroy(mixed $id): string
    {
        $dsClass = $this->datastoreClass();

        $row = $this->findRow($id);
        if ($row === null) {
            return $this->apiError(404, 'Not found');
        }

        // Delete exactly the row that was found, by its own key value, with a
        // bound condition (never the raw URL value spliced into SQL).
        $criteria = new Criteria();
        foreach ($this->rowKey($row) as $field => $value) {
            $criteria->add($field, '=', $value);
        }
        (new $dsClass())->delete($criteria);

        $this->afterDestroy($row);

        return $this->noContent();
    }

    // ── Internal helpers ──────────────────────────────────────────────────────

    /**
     * Load one row by primary key as a plain array, or null when the id is
     * not a scalar / key map or no row matches.
     *
     * @param  mixed $id
     * @return array|null
     */
    protected function findRow(mixed $id): ?array
    {
        if (!is_scalar($id) && !(is_array($id) && $id !== [] && !array_is_list($id))) {
            return null;
        }
        $dsClass = $this->datastoreClass();
        try {
            $row = $dsClass::findById($id);
        } catch (\Taphra\Db\DataStoreException $e) {
            return null; // malformed id (e.g. ?id[]=…): treat as not found
        }
        return $row === null ? null : $this->rowToArray($row);
    }

    /**
     * Primary key column => value for a loaded row.
     *
     * @param  array $row
     * @return array<string, mixed>
     */
    protected function rowKey(array $row): array
    {
        $dsClass = $this->datastoreClass();
        $pk      = array_keys((new $dsClass())->getPrimaryKey()) ?: ['id'];
        $key     = [];
        foreach ($pk as $field) {
            $key[$field] = $row[$field] ?? null;
        }
        return $key;
    }

    /** A DataStoreRow (or any row shape) as a plain array for ApiResource / hooks. */
    protected function rowToArray(mixed $row): array
    {
        if ($row instanceof DataStoreRow) {
            return $row->toArray();
        }
        return is_array($row) ? $row : (array) $row;
    }

    // ── Lifecycle hooks ───────────────────────────────────────────────────────

    /**
     * Called after a resource is successfully created. Override to add side-effects.
     * e.g. fire events, send notifications, invalidate cache.
     *
     * @param  array $row  The newly-created row as fetched from the database.
     */
    protected function afterStore(array $row): void {}

    /**
     * Called after a resource is successfully updated.
     *
     * @param  array $row  The updated row as fetched from the database.
     */
    protected function afterUpdate(array $row): void {}

    /**
     * Called after a resource is successfully deleted.
     *
     * @param  array $row  The row as it was before deletion.
     */
    protected function afterDestroy(array $row): void {}
}

<?php
namespace Taphra;

/**
 * Pre-action validation and authorisation object.
 *
 * Subclass in `app/Requests/` and type-hint it on a controller action method.
 * FrontController detects the type hint via reflection, instantiates the
 * request from the current input data, calls authorize(), and passes the
 * validated object to the action.
 *
 * ## Defining a request
 *
 *   // app/Requests/CreateUserRequest.php
 *   class CreateUserRequest extends FormRequest {
 *       public function rules(): array {
 *           return [
 *               'name'     => 'required|min:2|max:100',
 *               'email'    => 'required|email',
 *               'password' => 'required|min:8',
 *               'role'     => 'required|in:admin,editor,viewer',
 *           ];
 *       }
 *       public function authorize(): bool {
 *           return Auth::check();     // only authenticated users
 *       }
 *   }
 *
 * ## Using in a controller
 *
 *   class ApiUserController extends AppRestController {
 *       public function create(CreateUserRequest $request) {
 *           if ($request->fails()) {
 *               return $this->apiError(422, 'Validation failed', ['errors' => $request->errors()]);
 *           }
 *           $data = $request->validated();   // only fields listed in rules()
 *           // …
 *       }
 *   }
 *
 * FrontController resolves and injects the FormRequest automatically; you
 * never call `new CreateUserRequest` yourself.
 *
 * ## Accessing input
 *
 *   $request->all()           // all input (GET + POST + JSON body merged)
 *   $request->validated()     // only fields declared in rules()
 *   $request->get('email')    // single field, null if missing
 *   $request->get('role', 'viewer')  // with default
 *   $request->has('name')     // bool
 *
 * ## Authorization
 *
 * Override authorize() to gate the action. Returning false throws a
 * TaphraException with code FORBIDDEN before the action runs. The default
 * implementation returns true (permit all).
 */
abstract class FormRequest
{
    /** @var array<string, mixed> Merged input data (GET + POST + JSON body). */
    private $data;

    /** @var Validator|null Lazily initialised on first call to fails() / errors() / validated(). */
    private $validator = null;

    /**
     * @param array<string, mixed> $data Merged request input.
     */
    public function __construct(array $data)
    {
        $this->data = $data;
    }

    // -------------------------------------------------------------------------
    // Contract — implement in subclasses
    // -------------------------------------------------------------------------

    /**
     * Validation rules in Validator::make() format.
     *
     * @return array<string, string|string[]>
     */
    abstract public function rules(): array;

    /**
     * Authorise this request. Return false to reject with a 403-style exception.
     *
     * @return bool
     */
    public function authorize(): bool
    {
        return true;
    }

    // -------------------------------------------------------------------------
    // Validation accessors
    // -------------------------------------------------------------------------

    /**
     * Return true if validation has failed.
     *
     * Triggers validation on first call.
     *
     * @return bool
     */
    public function fails(): bool
    {
        return $this->validator()->fails();
    }

    /**
     * Return all validation errors keyed by field name.
     *
     * Triggers validation on first call.
     *
     * @return array<string, string[]>
     */
    public function errors(): array
    {
        return $this->validator()->errors();
    }

    /**
     * Return only the input fields declared in rules(), once they have passed them.
     *
     * Triggers validation on first call. Input that fails the rules is never
     * returned: the call throws a ValidationException (HTTP 422) with the
     * errors, so saving validated() data cannot save invalid input even when
     * the action does not check fails() first.
     *
     * @return array<string, mixed>
     * @throws \Taphra\Exceptions\ValidationException When the input fails the rules
     */
    public function validated(): array
    {
        if ($this->validator()->fails()) {
            throw new \Taphra\Exceptions\ValidationException($this->validator()->errors());
        }
        return array_intersect_key($this->data, $this->rules());
    }

    // -------------------------------------------------------------------------
    // Input accessors
    // -------------------------------------------------------------------------

    /**
     * Return all merged input data (GET + POST + JSON body).
     *
     * @return array<string, mixed>
     */
    public function all(): array
    {
        return $this->data;
    }

    /**
     * Return a single input value.
     *
     * @param  string $key
     * @param  mixed  $default
     * @return mixed
     */
    public function get(string $key, mixed $default = null): mixed
    {
        return array_key_exists($key, $this->data) ? $this->data[$key] : $default;
    }

    /**
     * Return true if $key exists in the input (value may be null or empty).
     *
     * @param  string $key
     * @return bool
     */
    public function has(string $key): bool
    {
        return array_key_exists($key, $this->data);
    }

    // -------------------------------------------------------------------------
    // Factory
    // -------------------------------------------------------------------------

    /**
     * Build an instance from the current PHP superglobals.
     *
     * Merges $_GET, $_POST, and a JSON body (if Content-Type is application/json).
     * Called automatically by FrontController for each injected FormRequest.
     *
     * @return static
     */
    public static function fromGlobals(): self
    {
        $data = array_merge($_GET, $_POST);

        $ct = isset($_SERVER['CONTENT_TYPE']) ? (string) $_SERVER['CONTENT_TYPE'] : '';
        if (Request::isJsonContentType($ct)) {
            $raw = (string) file_get_contents('php://input');
            $json = json_decode($raw, true);
            if (is_array($json)) {
                $data = array_merge($data, $json);
            }
        }

        return new static($data);
    }

    // -------------------------------------------------------------------------
    // Internal
    // -------------------------------------------------------------------------

    /**
     * Lazily build and run the validator.
     *
     * @return Validator
     */
    private function validator(): Validator
    {
        if ($this->validator === null) {
            $this->validator = Validator::make($this->data, $this->rules())->validate();
        }
        return $this->validator;
    }
}

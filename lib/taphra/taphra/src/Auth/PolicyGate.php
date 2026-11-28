<?php
namespace Taphra\Auth;

/**
 * Resolves and enforces resource authorization policies.
 *
 * Policies are discovered by convention from app/Policies/:
 *   'Post'    → PostPolicy     (app/Policies/PostPolicy.php)
 *   'BlogPost' → BlogPostPolicy
 *
 * Policies can also be registered explicitly:
 *   PolicyGate::register('Post', PostPolicy::class);
 *
 * The current user is resolved automatically from JWT payload or session.
 * Override the resolver for custom auth:
 *   PolicyGate::setUserResolver(fn() => Auth::user());
 *
 * Usage from a controller via the authorize() / can() helpers:
 *   $this->authorize('update', 'Post', $post);  // throws 403 on denial
 *   $this->can('delete', 'Post', $post);         // returns bool
 *
 * Usage from anywhere:
 *   PolicyGate::authorize('update', 'Post', $post);
 *   PolicyGate::check('view', 'Post', $post);
 */
class PolicyGate
{
    /** @var array<string, string>  resource name → policy class */
    private static $policies = [];

    /** @var callable|null */
    private static $userResolver = null;

    // ── Registration ─────────────────────────────────────────────────────────

    /**
     * Explicitly register a policy class for a resource name.
     *
     * @param string $resource    Resource name (e.g. 'Post', 'BlogPost')
     * @param string $policyClass Fully-qualified policy class name
     */
    public static function register(string $resource, string $policyClass): void
    {
        self::$policies[$resource] = $policyClass;
    }

    /**
     * Override the default user resolver.
     *
     * The callable should return the current user (array, object, or null).
     *
     * @param callable $resolver
     */
    public static function setUserResolver(callable $resolver): void
    {
        self::$userResolver = $resolver;
    }

    // ── Checking ─────────────────────────────────────────────────────────────

    /**
     * Check whether the given ability is granted for the current user.
     *
     * @param  string     $ability   Policy method name (e.g. 'update')
     * @param  string     $policy    Resource/policy name (e.g. 'Post') or full class name
     * @param  mixed      $resource  Resource data forwarded to the policy method (optional)
     * @param  mixed      $user      Override the resolved user (optional)
     * @return bool
     */
    public static function check(string $ability, string $policy, mixed $resource = null, mixed $user = null): bool
    {
        $user       = $user ?? self::resolveUser();
        $policyObj  = self::resolvePolicy($policy);

        if ($policyObj === null) {
            return false;
        }

        // before() hook — return true/false to short-circuit, null to continue
        $before = $policyObj->before($user);
        if ($before !== null) {
            return (bool) $before;
        }

        if (!method_exists($policyObj, $ability)) {
            return false;
        }

        if ($resource !== null) {
            return (bool) $policyObj->{$ability}($user, $resource);
        }

        return (bool) $policyObj->{$ability}($user);
    }

    /**
     * Assert the given ability is granted; throw a 403 TaphraException otherwise.
     *
     * @param  string $ability
     * @param  string $policy
     * @param  mixed  $resource
     * @param  mixed  $user
     * @throws TaphraException
     */
    public static function authorize(string $ability, string $policy, mixed $resource = null, mixed $user = null): void
    {
        if (!self::check($ability, $policy, $resource, $user)) {
            throw new \Taphra\Exceptions\ForbiddenException(
                'This action is unauthorized.'
            );
        }
    }

    // ── Resolution ───────────────────────────────────────────────────────────

    /**
     * Resolve the current user via the Auth facade, or a custom resolver.
     *
     * @return mixed
     */
    public static function resolveUser()
    {
        if (self::$userResolver !== null) {
            return call_user_func(self::$userResolver);
        }

        // Soft-couple to the Taphra Auth facade so this package works standalone
        // (no \Taphra\Auth loaded) when a custom userResolver has been set above.
        if (class_exists(\Taphra\Auth::class)) {
            return \Taphra\Auth::user();
        }

        return null;
    }

    /**
     * Instantiate the policy object for a given resource/policy name.
     *
     * Resolution order:
     *  1. Exact class name (if $policy contains a backslash or ends in 'Policy')
     *  2. Explicit registration via register()
     *  3. Convention: {$policy}Policy class, auto-loaded from APP_PATH/Policies/
     *
     * @param  string $policy
     * @return Policy|null
     */
    private static function resolvePolicy(string $policy): ?Policy
    {
        // 1. Already a class name
        $className = null;
        if (strpos($policy, '\\') !== false) {
            $className = $policy;
        } elseif (substr($policy, -6) === 'Policy' && class_exists($policy)) {
            $className = $policy;
        }

        // 2. Explicit registration
        if ($className === null && isset(self::$policies[$policy])) {
            $className = self::$policies[$policy];
        }

        // 3. Convention discovery from app/Policies/
        // Prefer the namespaced class (PSR-4 autoloads it — no require_once needed).
        if ($className === null) {
            $conventionName = $policy . 'Policy';
            $ns = defined('APP_NAMESPACE') ? APP_NAMESPACE : '';
            if ($ns) {
                $fqName = $ns . '\\Policies\\' . $conventionName;
                if (class_exists($fqName)) {
                    $className = $fqName;
                }
            }
            // Fall back to bare class name (global namespace or pre-namespace apps).
            if ($className === null && class_exists($conventionName)) {
                $className = $conventionName;
            }
        }

        if ($className === null || !class_exists($className)) {
            return null;
        }

        $obj = new $className();
        if (!($obj instanceof Policy)) {
            return null;
        }

        return $obj;
    }
}

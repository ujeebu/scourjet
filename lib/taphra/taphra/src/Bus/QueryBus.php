<?php
namespace Taphra\Bus;

use Psr\Container\ContainerInterface;

/**
 * Dispatches query objects to their handlers.
 *
 * Identical to CommandBus but semantically distinct: queries are read-only
 * operations that return data without modifying state. Using a separate class
 * makes the intent visible at the call site and lets you apply different
 * middleware to reads vs. writes (e.g. caching on queries, transactions on commands).
 *
 * ## Handler resolution
 *
 * Convention, after setHandlerNamespace('App\QueryHandlers'):
 * GetActiveUsersQuery → App\QueryHandlers\GetActiveUsersQueryHandler
 * (`php taphra make:handler GetActiveUsers --query` writes that class).
 * When no such class exists, APP_NAMESPACE\Handlers\GetActiveUsersHandler is
 * tried, with or without setHandlerNamespace().
 *
 * ## Usage
 *
 *   $bus   = new QueryBus($container);
 *   $users = $bus->query(new GetActiveUsersQuery(page: 1, perPage: 20));
 *
 * Wire via a service provider:
 *
 *   $this->app->bind(QueryBus::class, fn($c) => new QueryBus($c));
 *
 * @see CommandBus  For full documentation on resolution, middleware, and wiring.
 */
class QueryBus extends CommandBus
{
    /**
     * Create a query bus. The container is used the same way as in CommandBus.
     */
    public function __construct(?ContainerInterface $container = null)
    {
        parent::__construct($container);
    }

    /**
     * Dispatch a query and return the result.
     *
     * @param  object $query
     * @return mixed  The query result
     * @throws HandlerNotFoundException  When no handler can be resolved
     */
    public function query(object $query)
    {
        return $this->dispatch($query);
    }

    /**
     * Fall back to App\Handlers\ when App\QueryHandlers\ yields nothing.
     */
    protected function resolveByConvention(string $commandClass): ?object
    {
        // Try QueryHandlers\ first (preferred for queries)
        $result = parent::resolveByConvention($commandClass);
        if ($result !== null) {
            return $result;
        }

        // Fall back to Handlers\ (common single-handler-directory layout)
        if (defined('APP_NAMESPACE') && APP_NAMESPACE !== '') {
            $fallbackNs   = APP_NAMESPACE . '\\Handlers';
            $basename     = $this->stripSuffix(substr(strrchr('\\' . $commandClass, '\\'), 1), 'Query');
            $candidate    = $fallbackNs . '\\' . $basename . 'Handler';
            if (class_exists($candidate)) {
                return $this->make($candidate);
            }
        }

        return null;
    }
}

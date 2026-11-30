<?php
namespace Taphra\Bus;

/**
 * Thrown by CommandBus / QueryBus when no handler can be resolved for a message.
 *
 * Check:
 *  - A handler class exists with the conventional name (e.g. RegisterUserHandler)
 *  - The class is in the expected namespace (APP_NAMESPACE\Handlers\ or APP_NAMESPACE\QueryHandlers\)
 *  - Or you have explicitly registered it via CommandBus::register()
 */
class HandlerNotFoundException extends \RuntimeException implements \Taphra\TaphraExceptionInterface {}

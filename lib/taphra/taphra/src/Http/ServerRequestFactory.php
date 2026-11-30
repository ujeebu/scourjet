<?php
namespace Taphra\Http;

use Nyholm\Psr7\Factory\Psr17Factory;
use Nyholm\Psr7Server\ServerRequestCreator;
use Psr\Http\Message\ServerRequestInterface;

/**
 * Builds a PSR-7 ServerRequest from PHP superglobals.
 *
 * The route is read from the request URI (see RoutePath); an __Uu__ query
 * parameter, if any, is kept in getQueryParams() as sent.
 */
class ServerRequestFactory
{
    /**
     * Create a ServerRequest populated from the current PHP superglobals.
     *
     * @return ServerRequestInterface
     */
    public static function fromGlobals(): ServerRequestInterface
    {
        $psr17Factory = new Psr17Factory();
        $creator      = new ServerRequestCreator(
            $psr17Factory, // ServerRequestFactory
            $psr17Factory, // UriFactory
            $psr17Factory, // UploadedFileFactory
            $psr17Factory  // StreamFactory
        );
        return $creator->fromGlobals();
    }
}

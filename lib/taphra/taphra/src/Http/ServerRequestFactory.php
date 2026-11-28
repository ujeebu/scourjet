<?php
namespace Taphra\Http;

use Nyholm\Psr7\Factory\Psr17Factory;
use Nyholm\Psr7Server\ServerRequestCreator;
use Psr\Http\Message\ServerRequestInterface;

/**
 * Builds a PSR-7 ServerRequest from PHP superglobals.
 *
 * Taphra encodes the URL path in $_GET['__Uu__'] (set by the web-server
 * rewrite rule). The raw ServerRequest returned here preserves that param
 * in getQueryParams() so callers can inspect or strip it as needed.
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

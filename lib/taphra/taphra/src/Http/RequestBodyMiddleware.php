<?php
namespace Taphra\Http;

use Nyholm\Psr7\Factory\Psr17Factory;
use Nyholm\Psr7Server\ServerRequestCreator;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;

/**
 * Unified request body parser.
 *
 * Parses the incoming request body into a structured array and attaches it
 * as the PSR-7 parsed body, based on Content-Type:
 *
 *   application/json           → json_decode() into array (an object or
 *                                 array only; a scalar JSON body is left unparsed)
 *   application/x-www-form-urlencoded → parse_str() into array
 *   multipart/form-data        → $_POST + $_FILES already parsed by PHP;
 *                                 re-attaches them (the files as
 *                                 UploadedFileInterface objects) so the
 *                                 request is self-contained
 *
 * Requests that already have a parsed body set are passed through unchanged.
 * Non-matching Content-Types are also passed through unchanged.
 *
 * This supersedes JsonBodyMiddleware (which only handles JSON). Both can
 * co-exist: if JsonBodyMiddleware runs first and sets a parsed body,
 * this middleware will skip parsing.
 */
class RequestBodyMiddleware implements MiddlewareInterface
{
    /**
     * Attach the parsed body (and, for multipart, the uploaded files unless
     * the request already has some) by Content-Type, then pass the request
     * on. Invalid JSON and a scalar or null JSON value are left unparsed
     * without an error response.
     */
    public function process(
        ServerRequestInterface $request,
        RequestHandlerInterface $handler
    ): ResponseInterface {
        // Already parsed — skip
        if ($request->getParsedBody() !== null) {
            return $handler->handle($request);
        }

        $contentType = strtolower($request->getHeaderLine('Content-Type'));

        if (strpos($contentType, 'application/json') !== false) {
            $raw     = (string) $request->getBody();
            $decoded = json_decode($raw, true);
            if (is_array($decoded)) {
                $request = $request->withParsedBody($decoded);
            }
        } elseif (strpos($contentType, 'application/x-www-form-urlencoded') !== false) {
            $raw = (string) $request->getBody();
            $data = [];
            parse_str($raw, $data);
            $request = $request->withParsedBody($data);
        } elseif (strpos($contentType, 'multipart/form-data') !== false) {
            // PHP has already parsed multipart into $_POST / $_FILES.
            // Re-attach from server params so the PSR-7 object is consistent.
            $serverParams = $request->getServerParams();
            $post  = $_POST;   // PHP-parsed form fields
            $files = $_FILES;  // PHP-parsed file uploads
            if (!empty($post)) {
                $request = $request->withParsedBody($post);
            }
            if (!empty($files) && $request->getUploadedFiles() === []) {
                $request = $request->withUploadedFiles(self::uploadedFiles($files));
            }
        }

        return $handler->handle($request);
    }

    /**
     * $_FILES as PSR-7 UploadedFileInterface objects, nested fields
     * (photos[], doc[a][b]) included, built the way ServerRequestFactory
     * builds them.
     *
     * @param  array<string, mixed> $files
     * @return array<string, mixed>
     */
    private static function uploadedFiles(array $files): array
    {
        $factory = new Psr17Factory();
        return (new ServerRequestCreator($factory, $factory, $factory, $factory))
            ->fromArrays(['REQUEST_METHOD' => 'POST'], [], [], [], null, $files)
            ->getUploadedFiles();
    }
}

<?php
namespace Taphra\Http;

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
 *   application/json           → json_decode() into array
 *   application/x-www-form-urlencoded → parse_str() into array
 *   multipart/form-data        → $_POST + $_FILES already parsed by PHP;
 *                                 re-attaches them from server params so the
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
            if (json_last_error() === JSON_ERROR_NONE && $decoded !== null) {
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
            if (!empty($files)) {
                $request = $request->withUploadedFiles($files);
            }
        }

        return $handler->handle($request);
    }
}

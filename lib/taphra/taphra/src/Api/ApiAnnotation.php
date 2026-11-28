<?php
namespace Taphra\Api;

/**
 * Parses OpenAPI-style docblock annotations from controller method comments.
 *
 * Supported tags:
 *
 *   @ApiRoute(method="GET", path="/api/v1/users", summary="List users", description="...")
 *   @ApiTag("Users")
 *   @ApiParam(name="id", in="path", type="integer", required="true", description="User ID")
 *   @ApiParam(name="page", in="query", type="integer", description="Page number")
 *   @ApiBody(description="User payload", required="true", schema="UserRequest")
 *   @ApiResponse(status=200, description="Success")
 *   @ApiResponse(status=404, description="Not found")
 *   @ApiSecurity("bearerAuth")
 *
 * Usage:
 *
 *   $annotations = ApiAnnotation::parseMethod($reflectionMethod);
 *   // Returns: [
 *   //   'route'    => ['method'=>'GET','path'=>'/api/v1/users','summary'=>'List users'],
 *   //   'tags'     => ['Users'],
 *   //   'params'   => [['name'=>'id','in'=>'path','type'=>'integer','required'=>true], ...],
 *   //   'body'     => ['description'=>'...','required'=>true,'schema'=>'UserRequest'] | null,
 *   //   'responses'=> [['status'=>200,'description'=>'Success'], ...],
 *   //   'security' => ['bearerAuth'],
 *   // ]
 */
class ApiAnnotation
{
    /**
     * Parse API annotations from a ReflectionMethod.
     *
     * @param  \ReflectionMethod $method
     * @return array|null  null if no @ApiRoute is present (method is not an API endpoint)
     */
    public static function parseMethod(\ReflectionMethod $method): ?array
    {
        $docblock = $method->getDocComment();
        if (!$docblock) {
            return null;
        }
        return self::parse($docblock);
    }

    /**
     * Parse API annotations from a raw docblock string.
     *
     * @param  string $docblock
     * @return array|null  null if @ApiRoute is absent
     */
    public static function parse(string $docblock): ?array
    {
        // Must have at least one API annotation to be considered
        if (strpos($docblock, '@Api') === false) {
            return null;
        }

        $result = [
            'route'     => null,
            'tags'      => [],
            'params'    => [],
            'body'      => null,
            'responses' => [],
            'security'  => [],
        ];

        // Extract each @ApiXxx line (may span multiple lines via continuation)
        preg_match_all('/@(ApiRoute|ApiTag|ApiParam|ApiBody|ApiResponse|ApiSecurity)\s*(\([^)]*\)|"[^"]*")/s', $docblock, $matches, PREG_SET_ORDER);

        foreach ($matches as $match) {
            $tag     = $match[1];
            $rawArgs = trim($match[2]);

            switch ($tag) {
                case 'ApiRoute':
                    $result['route'] = self::parseKeyValueArgs($rawArgs);
                    break;

                case 'ApiTag':
                    $result['tags'][] = self::parseStringArg($rawArgs);
                    break;

                case 'ApiParam':
                    $attrs = self::parseKeyValueArgs($rawArgs);
                    if (!empty($attrs['name'])) {
                        if (isset($attrs['required'])) {
                            $attrs['required'] = filter_var($attrs['required'], FILTER_VALIDATE_BOOLEAN);
                        }
                        $result['params'][] = $attrs;
                    }
                    break;

                case 'ApiBody':
                    $attrs = self::parseKeyValueArgs($rawArgs);
                    if (isset($attrs['required'])) {
                        $attrs['required'] = filter_var($attrs['required'], FILTER_VALIDATE_BOOLEAN);
                    }
                    $result['body'] = $attrs;
                    break;

                case 'ApiResponse':
                    $attrs = self::parseKeyValueArgs($rawArgs);
                    if (!empty($attrs['status'])) {
                        $attrs['status'] = (int) $attrs['status'];
                        $result['responses'][] = $attrs;
                    }
                    break;

                case 'ApiSecurity':
                    $result['security'][] = self::parseStringArg($rawArgs);
                    break;
            }
        }

        // Only return if there's a route annotation
        if ($result['route'] === null) {
            return null;
        }

        return $result;
    }

    // -------------------------------------------------------------------------
    // Internals
    // -------------------------------------------------------------------------

    /**
     * Parse ("key"="value", key2="value2") or (key=value, …) into an array.
     */
    private static function parseKeyValueArgs(string $raw): array
    {
        // Strip surrounding parens if present
        $raw = trim($raw, '()');

        $result = [];

        // Match key="value" or key=value pairs
        preg_match_all('/(\w+)\s*=\s*(?:"([^"]*)"|(\S+?)(?=\s*[,)]|$))/', $raw, $matches, PREG_SET_ORDER);
        foreach ($matches as $m) {
            $key   = $m[1];
            $value = $m[2] !== '' ? $m[2] : $m[3];
            $result[$key] = trim($value, ' ,');
        }

        return $result;
    }

    /**
     * Extract a bare string argument: ("value") → "value".
     */
    private static function parseStringArg(string $raw): string
    {
        return trim($raw, '() "\'');
    }
}

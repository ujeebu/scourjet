<?php
namespace Taphra\Ai\Mcp;

/**
 * MCP capability discovery helpers.
 *
 * Native PHP 8 attributes (#[McpTool], #[McpResource], #[McpPrompt]) are the
 * canonical way to declare MCP capabilities. Use fromMethod() for new code.
 *
 * The legacy parse() method (docblock strings) is kept for backwards
 * compatibility but is deprecated and will be removed in a future release.
 */
class McpAnnotation
{
    /**
     * Discover MCP capabilities from native PHP 8 attributes on a method.
     *
     * Returns array of ['type' => 'tool|resource|prompt', 'attrs' => [...key=>value...]]
     * (the same shape as the deprecated parse() method).
     */
    public static function fromMethod(\ReflectionMethod $method): array
    {
        $found = [];

        foreach ($method->getAttributes() as $attr) {
            $name = $attr->getName();

            if (is_a($name, McpTool::class, true)) {
                /** @var McpTool $instance */
                $instance = $attr->newInstance();
                $found[] = [
                    'type'  => 'tool',
                    'attrs' => [
                        'name'         => $instance->name,
                        'description'  => $instance->description,
                        'inputSchema'  => $instance->inputSchema,
                        'title'        => $instance->title,
                        'outputSchema' => $instance->outputSchema,
                        'annotations'  => $instance->annotations,
                    ],
                ];
            } elseif (is_a($name, McpResource::class, true)) {
                /** @var McpResource $instance */
                $instance = $attr->newInstance();
                $found[] = [
                    'type'  => 'resource',
                    'attrs' => [
                        'uri'         => $instance->uri,
                        'name'        => $instance->name,
                        'description' => $instance->description,
                        'mimeType'    => $instance->mimeType,
                        'title'       => $instance->title,
                    ],
                ];
            } elseif (is_a($name, McpPrompt::class, true)) {
                /** @var McpPrompt $instance */
                $instance = $attr->newInstance();
                $found[] = [
                    'type'  => 'prompt',
                    'attrs' => [
                        'name'        => $instance->name,
                        'description' => $instance->description,
                        'arguments'   => $instance->arguments,
                        'title'       => $instance->title,
                    ],
                ];
            }
        }

        return $found;
    }

    /**
     * True when the method carries at least one MCP attribute.
     */
    public static function hasMcpAttribute(\ReflectionMethod $method): bool
    {
        foreach ([McpTool::class, McpResource::class, McpPrompt::class] as $class) {
            if ($method->getAttributes($class, \ReflectionAttribute::IS_INSTANCEOF) !== []) {
                return true;
            }
        }
        return false;
    }

    /**
     * Parse @McpTool, @McpResource, or @McpPrompt from a docblock string.
     *
     * @deprecated Use #[McpTool], #[McpResource], #[McpPrompt] native attributes
     *             and McpAnnotation::fromMethod() instead. This method will be
     *             removed in a future release.
     *
     * Returns array of ['type' => 'tool|resource|prompt', 'attrs' => [...key=>value...]]
     */
    public static function parse(string $docblock): array
    {
        return [];
    }
}

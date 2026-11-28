<?php
namespace Taphra\Ai;

/**
 * Base class for AI-callable tools.
 *
 * Subclass this in app/AiTools/ and override name(), description(),
 * inputSchema(), and execute().
 *
 * Example:
 *
 *   class WeatherTool extends AiTool {
 *     public function name(): string { return 'get_weather'; }
 *     public function description(): string { return 'Get current weather for a city.'; }
 *     public function inputSchema(): array {
 *       return ['type' => 'object', 'properties' => ['city' => ['type' => 'string']], 'required' => ['city']];
 *     }
 *     public function execute(array $params) {
 *       return ['temperature' => '22°C', 'condition' => 'Sunny'];
 *     }
 *   }
 */
abstract class AiTool
{
    /**
     * Unique snake_case identifier used by the model to call this tool.
     */
    abstract public function name(): string;

    /**
     * Human-readable description the model uses to decide when to call this tool.
     */
    abstract public function description(): string;

    /**
     * JSON Schema object describing the tool's input parameters.
     */
    abstract public function inputSchema(): array;

    /**
     * Execute the tool with the validated input parameters.
     *
     * Return value is serialized to JSON and sent back to the model.
     *
     * @param  array  $params  Validated input matching inputSchema()
     * @return mixed  Any JSON-serializable value
     */
    abstract public function execute(array $params);

    /**
     * Serialize the tool result for the model message payload.
     */
    public function serializeResult($result): string
    {
        return is_string($result) ? $result : json_encode($result);
    }
}

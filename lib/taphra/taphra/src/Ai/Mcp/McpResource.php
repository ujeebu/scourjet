<?php
namespace Taphra\Ai\Mcp;

// The McpResource attribute lives in the taphra/ai package
// (packages/ai/src/Mcp/McpResource.php), which the autoloader resolves first for
// the Taphra\Ai\ namespace. This file only makes sure that class is loaded,
// so code that requires this path directly keeps working without declaring
// the class a second time.
\class_exists(\Taphra\Ai\Mcp\McpResource::class);

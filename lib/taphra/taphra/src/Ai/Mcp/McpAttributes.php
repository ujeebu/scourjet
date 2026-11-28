<?php
namespace Taphra\Ai\Mcp;

// Backward-compatibility shim — individual PSR-4 files are the canonical source.
// McpTool, McpResource, and McpPrompt are now defined in their own files so
// the PSR-4 autoloader can resolve them by class name without scanning this file.
require_once __DIR__ . '/McpTool.php';
require_once __DIR__ . '/McpResource.php';
require_once __DIR__ . '/McpPrompt.php';

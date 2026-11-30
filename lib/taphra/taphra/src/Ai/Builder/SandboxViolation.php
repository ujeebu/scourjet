<?php
namespace Taphra\Ai\Builder;

/**
 * Thrown when a path or command asked for by the builder would reach
 * outside the project, or is not allowed for another safety reason.
 */
class SandboxViolation extends \RuntimeException
{
}

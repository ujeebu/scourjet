<?php
namespace App\Lib\Harvester\Llm;

/** A call that failed when the run was recorded fails again in its replay, with the same message. */
final class LlmReplayedError extends \RuntimeException
{
    public function __construct(string $message, public readonly string $recordedClass = '')
    {
        parent::__construct($message);
    }
}

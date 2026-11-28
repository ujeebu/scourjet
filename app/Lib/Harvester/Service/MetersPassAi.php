<?php
namespace App\Lib\Harvester\Service;

/** An executor whose pass has an AI meter (its cap and its spend): the pass end's own AI is counted in it. */
interface MetersPassAi
{
    /** The meter of the pass being executed, or the last one (null before any). */
    public function passMeter(): ?\App\Lib\Harvester\LlmMeter;
}

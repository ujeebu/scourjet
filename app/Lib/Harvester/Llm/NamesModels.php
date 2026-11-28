<?php
namespace App\Lib\Harvester\Llm;

/** A client that can give a copy of itself whose extracts ask the provider for the model each call names. */
interface NamesModels
{
    /** A copy of this client whose extracts send the call's model by name, on an Anthropic provider only. */
    public function namingModels(): Llm;
}

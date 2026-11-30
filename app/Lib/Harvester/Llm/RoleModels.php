<?php
namespace App\Lib\Harvester\Llm;

use App\Lib\Harvester\Parked;

/** Which client a role asks its model through: the switch (parked named_model) decides whether a role's model is asked by name. */
final class RoleModels
{
    /** The client the dataset synthesizer asks through: one that names its model while named_model is on, else $llm itself. */
    public static function forSynthesizer(Llm $llm): Llm
    {
        return Parked::on('named_model') && $llm instanceof NamesModels ? $llm->namingModels() : $llm;
    }

    /**
     * The client the request's reading asks through (Understanding\AssignmentReader): one that names its model, on an Anthropic
     * client only, whatever named_model says. A client that sends no model is answered by its configured one (Claude Haiku 5.5
     * answered the reading that names Claude Sonnet 5.5, live, 2026-11-24), so the impact of its choices moved from run to run.
     * The reading runs only while understand_first is on (on as committed, in both editions; SJ_FEATURES_OFF turns it off).
     */
    public static function forReading(Llm $llm): Llm
    {
        return $llm instanceof NamesModels ? $llm->namingModels() : $llm;
    }
}

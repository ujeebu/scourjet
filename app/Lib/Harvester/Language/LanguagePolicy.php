<?php
namespace App\Lib\Harvester\Language;

/**
 * The one language policy the drafting prompts share (M6): what is said once here is said the
 * same way to the drafter (ConfigSynthesizer) and the planner (Planner), so a request in French,
 * Arabic or Japanese is drafted in its own language and searched in the search's languages.
 *
 * Not yet in the prompts of a pass (the reader, the row judge, the self-check): those are
 * recorded, and a change to them needs a live canary before the frozen replays may answer it.
 */
final class LanguagePolicy
{
    public static function drafting(): string
    {
        return "LANGUAGE POLICY (whatever language the request is in):\n"
            . "- Copy what the request and the pages write as they write it: never translate, transliterate or re-spell a name, a place, a value or a unit.\n"
            . "- Name the columns and the entity type (entity_type, entity_plural, entity_synonyms) in the language the request is written in, "
            . "as the request would name them; in a script written with spaces, join a column name's words with underscores; never translate them into English.\n"
            . "- Write search queries in the languages listed in sources.languages, each query in one of them, aimed at the sources pages in those languages "
            . "are on (local directories, registries, associations); English only when English is listed.\n"
            . "- A place is named as its own sources name it.\n";
    }
}

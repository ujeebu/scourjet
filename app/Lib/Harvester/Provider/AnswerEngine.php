<?php
namespace App\Lib\Harvester\Provider;

/**
 * An answer engine a prompt is forwarded to (Ujeebu /chatgpt, /gemini): its reply as text. Used by
 * the tool policy to name candidates of a list (Discovery\ToolPolicy, Discovery\AnswerCandidates);
 * a reply is never a row, only names to look up on their own pages.
 */
interface AnswerEngine
{
    /** The engines this provider reaches (chatgpt, gemini). @return list<string> */
    public function answerEngines(): array;

    /** The engine's reply to $prompt, as text ('' when it gave none). @throws \RuntimeException when the call fails */
    public function answer(string $engine, string $prompt): string;
}

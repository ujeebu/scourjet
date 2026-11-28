<?php

namespace App\Test\Support;

use App\Lib\Harvester\Domain\Dataset;
use App\Lib\Harvester\Service\Assistant;

/**
 * The engine's assistant (Assistant) for the browser tests, until the engine's own lands: its replies scripted in a
 * JSON file, read on every message, so a test writes them before its browser sends anything.
 *
 *   {"replies": {"<the words as sent>": <a typed reply, AssistReply's contract>},
 *    "answers": {"<proposal id> <apply|skip>": <a typed reply>}}
 *
 * Words it has no reply for are left to the app's own routing (null), as the engine's assistant may do.
 */
final class ScriptedAssistant implements Assistant
{
    public function __construct(private readonly string $file) {}

    public function reply(Dataset $ds, string $text, array $state): ?array
    {
        $r = $this->script()['replies'][$text] ?? null;
        return is_array($r) ? $r : null;
    }

    public function answer(Dataset $ds, string $proposalId, string $action): ?array
    {
        $r = $this->script()['answers'][$proposalId . ' ' . $action] ?? null;
        return is_array($r) ? $r : null;
    }

    /** @return array{replies?: array<string, mixed>, answers?: array<string, mixed>} */
    private function script(): array
    {
        $raw = @file_get_contents($this->file);
        $d = is_string($raw) ? json_decode($raw, true) : null;
        return is_array($d) ? $d : [];
    }
}

<?php
namespace App\Lib\Edition\SelfHosted;

use App\Lib\Edition\KnowledgeBackend;
use App\Lib\Harvester\Knowledge\{HostKnowledge, KnowledgeScope};

/** Self-hosted knowledge: one store for the install (<storage>/knowledge), read and written by every search; no shared feed. */
final class LocalKnowledge implements KnowledgeBackend
{
    public function scope(string $storageDir): KnowledgeScope
    {
        return KnowledgeScope::single(new HostKnowledge(rtrim($storageDir, '/') . '/knowledge/hosts.json'));
    }

    public function unreachableForPass(): array { return []; }
}

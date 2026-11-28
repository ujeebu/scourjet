<?php
namespace App\Lib\Edition;

use App\Lib\Harvester\Knowledge\KnowledgeScope;

/**
 * Host knowledge: where what searches learn about sites is kept, and what shared facts a pass starts with.
 * Self-hosted (LocalKnowledge) the install keeps one local store that every search reads and writes, and no shared
 * feed is read. The hosted overlay keeps one store per workspace (customer content never crosses accounts), and reads
 * Ujeebu's shared facts about sites (the hosts its checks cannot reach); the knowledge network will plug in here.
 */
interface KnowledgeBackend
{
    /** Whose knowledge the searches of the storage at $storageDir read and write. */
    public function scope(string $storageDir): KnowledgeScope;

    /** The hosts a pass does not read, from the shared facts (host => blocked | login_wall); [] for none. @return array<string, string> */
    public function unreachableForPass(): array;
}

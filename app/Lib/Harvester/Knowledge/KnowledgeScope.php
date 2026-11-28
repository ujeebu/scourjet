<?php
namespace App\Lib\Harvester\Knowledge;

use App\Lib\Harvester\Domain\Dataset;

/**
 * Whose host knowledge a search reads and writes (the rules store and the host facts over it: HostKnowledge).
 *
 * Self-hosted: one store for the install (<storage>/knowledge/rules.json, the earlier host knowledge file hosts.json
 * imported into it), read and written by every search, as before. An install is one person's or one team's.
 *
 * Hosted: every account's searches run from one storage, so each workspace keeps its own store,
 * <storage>/knowledge/workspaces/<workspace>/rules.json (with its tool trace and the rows each tool found beside it):
 * everything taken from its requests, rows and marks. That is its productive sources with each kind's entity terms
 * and each search's subject words, what its search types and tools gave its kinds of entity (and the marks against
 * them), the layouts' recipes and facts (keyed by its columns, with the pages its searches read), and the host facts
 * taken from its rows and marks: a host's own contacts and the shared-phone verdicts, the fields its detail pages
 * held, the placeholders it showed, the rows it relayed, its reveals. Only how a host's pages are fetched, with no
 * customer content, is the install's (<storage>/knowledge/install/rules.json, HostKnowledge::FETCH_FACTS): what its
 * pages and its reveal reads cost, and what a crawl of it came to. A workspace's store starts empty. The install's
 * part starts with the fetch facts of the earlier shared store, which is read for them once and never written.
 */
final class KnowledgeScope
{
    /** @var array<string, HostKnowledge> workspace directory name => its knowledge (hosted) */
    private array $workspaces = [];

    private function __construct(
        private readonly ?HostKnowledge $install,
        private readonly ?string $storageDir = null,
        private readonly ?RulesStore $fetch = null,
    ) {}

    /** One store for every workspace (self-hosted, and tests). */
    public static function single(HostKnowledge $knowledge): self
    {
        return new self($knowledge);
    }

    /**
     * The scope of a server's storage: one store for the install ($hosted false), one per workspace ($hosted true), or, with
     * $hosted null, the one the edition's knowledge backend gives (Edition\Extensions::knowledge: self-hosted the install's).
     */
    public static function inStorage(string $storageDir, ?bool $hosted = null): self
    {
        if ($hosted === null) { return \App\Lib\Edition\Extensions::knowledge()->scope($storageDir); }
        $storageDir = rtrim($storageDir, '/');
        return $hosted ? self::ofWorkspaces($storageDir) : self::single(new HostKnowledge($storageDir . '/knowledge/hosts.json'));
    }

    /** One store per workspace under $storageDir/knowledge/workspaces, with the install's fetch facts beside them. */
    public static function ofWorkspaces(string $storageDir): self
    {
        $storageDir = rtrim($storageDir, '/');
        $fetch = new RulesStore($storageDir . '/knowledge/install/rules.json', null, RulesStore::DEFAULT_EXPIRY_DAYS, $storageDir);
        self::seed($fetch, $storageDir . '/knowledge/rules.json');
        return new self(null, $storageDir, $fetch);
    }

    /** True when each workspace has a store of its own (hosted). */
    public function perWorkspace(): bool
    {
        return $this->install === null;
    }

    /** The host knowledge a search of $workspaceId reads and writes. */
    public function of(string $workspaceId): HostKnowledge
    {
        if ($this->install !== null) {
            return $this->install;
        }
        $name = self::dirName($workspaceId);
        return $this->workspaces[$name] ??= new HostKnowledge(
            new RulesStore($this->storageDir . '/knowledge/workspaces/' . $name . '/rules.json', null, RulesStore::DEFAULT_EXPIRY_DAYS, $this->storageDir),
            $this->fetch,
        );
    }

    /** The rules store a search of $workspaceId reads and writes. */
    public function rules(string $workspaceId): RulesStore
    {
        return $this->of($workspaceId)->rules();
    }

    /** The host knowledge of the dataset's workspace. */
    public function forDataset(Dataset $d): HostKnowledge
    {
        return $this->of($d->workspaceId);
    }

    /**
     * A workspace's directory: its id when it is a plain name (the hosted edition's are), else a name made from a hash
     * of it, so two ids never share one; 'default' for none.
     */
    public static function dirName(string $workspaceId): string
    {
        if ($workspaceId === '') {
            return 'default';
        }
        return preg_match('/^[A-Za-z0-9_-]{1,64}$/', $workspaceId) === 1 ? $workspaceId : 'id-' . substr(hash('sha256', $workspaceId), 0, 32);
    }

    /**
     * The recipe field mappings' cache (Read\RecipeFieldMapper: a site recipe's fields mapped onto a search's columns,
     * by their names): the install's beside the synced site knowledge, as before; hosted, a workspace's own.
     */
    public static function mappingsFile(?string $workspaceId, ?bool $hosted = null): string
    {
        $synced = UjeebuKnowledge::defaultStorageDir();
        if ($workspaceId === null || !($hosted ?? \App\Lib\Account\Edition::isHosted())) {
            return $synced . '/mappings.json';
        }
        return dirname($synced) . '/workspaces/' . self::dirName($workspaceId) . '/mappings.json';
    }

    /**
     * The install's part starts with what the earlier shared store ($old, release 62's knowledge/rules.json) knew of
     * fetching each host (HostKnowledge::FETCH_FACTS), once: read, never written. Nothing else of it is carried over.
     */
    private static function seed(RulesStore $fetch, string $old): void
    {
        $file = (string) $fetch->file();
        if (is_file($file) || !is_file($old)) {
            return;
        }
        $hosts = [];
        foreach ((new RulesStore($old))->hostFacts() as $host => $facts) {
            $keep = array_intersect_key($facts, array_flip(HostKnowledge::FETCH_FACTS));
            if ($keep !== []) { $hosts[$host] = ['facts' => $keep]; }
        }
        $fetch->transform(static fn(array $all): array => (array) ($all['hosts'] ?? []) !== [] ? $all : ['hosts' => $hosts] + $all);
    }
}

<?php
namespace App\Lib\Local;

/**
 * The storage's format version, in <storage>/meta/format.json, so an image never serves storage it cannot read: the
 * container's start refuses a storage written by a newer ScourJet, and one that needs a migration this image has not run
 * (migrations are explicit, never at start). 1.0 beta is format 1; a storage with no stamp is a new one, or one from
 * before the stamp (also format 1), and is stamped on its first start.
 */
final class StorageFormat
{
    public const CURRENT = 1;

    public function __construct(private readonly string $metaDir) {}

    public static function app(): self
    {
        return new self(LocalConfig::metaDir());
    }

    private function file(): string
    {
        return $this->metaDir . '/format.json';
    }

    /** The stamped format (CURRENT once stamped here). @throws \RuntimeException when the stamp is there but unreadable */
    public function format(int $now): int
    {
        $d = PrivateFile::readJson($this->file());
        if ($d === []) {
            $d = PrivateFile::update($this->file(), static fn(array $old): array => $old !== [] ? $old : ['v' => 1, 'format' => self::CURRENT, 'since' => $now]);
        }
        return (int) ($d['format'] ?? 0);
    }

    /** Why this image must not serve the storage, in one sentence, or null. */
    public function problem(int $now): ?string
    {
        try {
            $f = $this->format($now);
        } catch (\RuntimeException) {
            return 'The storage format stamp (meta/format.json) cannot be read: restore it from a backup, or remove it if the storage is from this version.';
        }
        if ($f > self::CURRENT) {
            return 'This storage was written by a newer ScourJet (storage format ' . $f . '; this image reads format ' . self::CURRENT
                . '). Start the newer image again, or restore the backup made before the upgrade.';
        }
        if ($f < self::CURRENT) {
            return 'This storage needs migrating from format ' . $f . ' to ' . self::CURRENT . ': run `docker compose run --rm app scourjet migrate`, then start again.';
        }
        return null;
    }
}

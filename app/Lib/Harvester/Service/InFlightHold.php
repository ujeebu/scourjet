<?php
namespace App\Lib\Harvester\Service;

/**
 * A search's hold for a change on its way (InFlight): an exclusive flock on its lock file, the file saying what holds it. Taken
 * without waiting (another holder: null, and what holds it), released by release() or when it goes out of scope; the system frees
 * it when its process ends. One hold per file in a process: taken again there, it is a hold that holds nothing (a request inside
 * a request never refuses itself). A file that can't be opened holds nothing either: never stuck on a lock it can't take.
 */
final class InFlightHold
{
    /** @var array<string, true> the files this process holds */
    private static array $mine = [];

    /** @param resource|null $handle */
    private function __construct(private mixed $handle, private readonly string $file) {}

    /** A hold that holds nothing (no lock directory, or this process holds the search already). */
    public static function none(): self
    {
        return new self(null, '');
    }

    /** @param string $held what holds $file when another holder has it ('' when it does not say) */
    public static function take(string $file, string $kind, string &$held = ''): ?self
    {
        if (isset(self::$mine[$file])) { return self::none(); }
        $dir = dirname($file);
        if (!is_dir($dir)) { @mkdir($dir, 0777, true); }
        $h = @fopen($file, 'c+e');   // 'e': close-on-exec, never inherited by a worker spawned meanwhile
        if ($h === false) { return self::none(); }
        if (!flock($h, LOCK_EX | LOCK_NB)) {
            $held = trim((string) stream_get_contents($h, 32, 0));
            fclose($h);
            return null;
        }
        ftruncate($h, 0);
        fwrite($h, $kind);
        fflush($h);
        self::$mine[$file] = true;
        return new self($h, $file);
    }

    public function release(): void
    {
        if ($this->handle === null) { return; }
        ftruncate($this->handle, 0);
        flock($this->handle, LOCK_UN);
        fclose($this->handle);
        $this->handle = null;
        unset(self::$mine[$this->file]);
    }

    public function __destruct()
    {
        $this->release();
    }
}

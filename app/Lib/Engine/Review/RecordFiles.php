<?php

declare(strict_types=1);

namespace App\Lib\Engine\Review;

/**
 * A folder of small JSON documents, one per request id (<id>.json), each written whole by rename so a reader never sees half
 * of one. The plans are written by the command line and the reviews by the web app, so the files keep the server's usual
 * permissions (no private mode): each side reads what the other wrote.
 */
final class RecordFiles
{
    public function __construct(private readonly string $dir) {}

    /** @return ?array<string, mixed> */
    public function get(string $id): ?array
    {
        $file = $this->file($id);
        if ($file === null || !is_file($file)) { return null; }
        $d = json_decode((string) @file_get_contents($file), true);
        return is_array($d) ? $d : null;
    }

    /** @param array<string, mixed> $doc */
    public function put(string $id, array $doc): void
    {
        $file = $this->file($id) ?? throw new \InvalidArgumentException('not a request id: ' . $id);
        if (!is_dir($this->dir) && !@mkdir($this->dir, 0777, true) && !is_dir($this->dir)) {
            throw new \RuntimeException('cannot make the folder ' . basename($this->dir));
        }
        $json = json_encode($doc, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION
            | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR);
        $tmp = $file . '.' . bin2hex(random_bytes(4)) . '.tmp';
        if (file_put_contents($tmp, $json . "\n") === false || !rename($tmp, $file)) {
            @unlink($tmp);
            throw new \RuntimeException('cannot write ' . basename($file));
        }
    }

    /** @return array<string, array<string, mixed>> every document, by id */
    public function all(): array
    {
        $out = [];
        foreach (glob($this->dir . '/*.json') ?: [] as $f) {
            $id = basename($f, '.json');
            if (($d = $this->get($id)) !== null) { $out[$id] = $d; }
        }
        return $out;
    }

    private function file(string $id): ?string
    {
        return preg_match(ReviewRequest::ID, $id) === 1 ? $this->dir . '/' . $id . '.json' : null;
    }
}
